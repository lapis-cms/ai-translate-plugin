<?php

declare(strict_types=1);

use Lapis\Audit\AuditLog;
use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Content\BlockRepository;
use Lapis\Content\PageRepository;
use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpServer;

use function Tempest\Container\get;

it('exposes translate_status and translate_page in tools/list and enforces read-only mode', function () {
    $fullCtx = new McpContext(transport: 'stdio', readOnly: false);
    $roCtx = new McpContext(transport: 'stdio', readOnly: true);

    $fullTools = $this->mcpRpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $fullCtx)['result']['tools'];
    $byName = [];

    foreach ($fullTools as $tool) {
        $byName[$tool['name']] = $tool;
    }

    expect($byName)
        ->toHaveKeys(['translate_status', 'translate_page'])
        ->and($byName['translate_status']['annotations']['readOnlyHint'])
        ->toBeTrue()
        ->and($byName['translate_status']['annotations']['idempotentHint'])
        ->toBeTrue()
        ->and($byName['translate_page']['annotations']['readOnlyHint'])
        ->toBeFalse()
        ->and($byName['translate_page']['annotations']['destructiveHint'])
        ->toBeFalse();

    $roNames = array_column(
        $this->mcpRpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $roCtx)['result']['tools'],
        'name',
    );
    expect($roNames)->toContain('translate_status')->not->toContain('translate_page');

    $blocked = $this->mcpRpc(
        [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'translate_page', 'arguments' => ['page_id' => 1, 'target_locale' => 'hu']],
        ],
        $roCtx,
    );
    expect($blocked['result']['isError'])
        ->toBeTrue()
        ->and($blocked['result']['content'][0]['text'])
        ->toContain('read-only');
});

it('reports provider status, locales, and missing translations via translate_status without leaking API keys', function () {
    $pages = get(PageRepository::class);
    $about = $pages->create('about', 'About', status: 'published', locale: 'en');
    $contact = $pages->create('contact', 'Contact', status: 'published', locale: 'en');
    $pages->duplicateToLocale($contact, 'hu', title: 'Kapcsolat', copyBlocks: false);

    $unconfigured = $this->mcpRpc([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'translate_status', 'arguments' => []],
    ])['result'];

    expect($unconfigured['isError'])
        ->toBeFalse()
        ->and($unconfigured['structuredContent']['configured'])
        ->toBeFalse()
        ->and($unconfigured['structuredContent']['provider'])
        ->toBeNull()
        ->and($unconfigured['structuredContent']['locales'])
        ->toBe(['en' => 'English', 'hu' => 'Magyar', 'de' => 'Deutsch']);

    $byId = [];

    foreach ($unconfigured['structuredContent']['pages'] as $entry) {
        $byId[$entry['id']] = $entry;
    }

    expect($byId[(int) $about->id]['missing_locales'])
        ->toBe(['hu', 'de'])
        ->and($byId[(int) $contact->id]['missing_locales'])
        ->toBe(['de']);

    $secret = $this->configureDeepL(':fx');
    $rawConfigured = (string) get(McpServer::class)->handleMessage((string) json_encode([
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/call',
        'params' => ['name' => 'translate_status', 'arguments' => []],
    ]));
    $configured = json_decode($rawConfigured, associative: true)['result'];

    expect($configured['structuredContent']['configured'])
        ->toBeTrue()
        ->and($configured['structuredContent']['provider'])
        ->toBe('deepl')
        ->and($rawConfigured)
        ->not->toContain($secret);
});

it('translates a page into a draft via translate_page with stubbed HTTP and attributes to the MCP user', function () {
    $pages = get(PageRepository::class);
    $blocks = get(BlockRepository::class);
    $source = $this->richSourcePage();

    $this->actingAsEditor('translator@example.com', Role::Editor);
    $user = get(Auth::class)->user();
    $userCtx = new McpContext(
        transport: 'http',
        readOnly: false,
        userId: $user['id'],
        userName: $user['name'],
        role: Role::Editor->value,
        clientName: 'Claude',
    );

    $this->configureDeepL(':fx');
    $this->fakeHttp([
        'api-free.deepl.com/v2/translate' => json_encode([
            'translations' => [
                ['text' => 'Rólunk'],
                ['text' => 'Ismerd meg a csapatunkat.'],
                ['text' => '<p>Látogasd meg <a href="/contact">az irodánkat</a> még ma.</p>'],
                ['text' => 'Lépj kapcsolatba'],
                ['text' => 'Gyors beállítás'],
                ['text' => '<p><strong>Percek</strong> alatt kész.</p>'],
                ['text' => 'Helló világ'],
                ['text' => 'A csapatunk'],
            ],
        ]),
    ]);

    $translated = $this->mcpRpc(
        [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'translate_page', 'arguments' => ['page_id' => (int) $source->id, 'target_locale' => 'hu']],
        ],
        $userCtx,
    )['result'];

    expect($translated['isError'])
        ->toBeFalse()
        ->and($translated['structuredContent'])
        ->toMatchArray([
            'path' => 'about',
            'url' => '/hu/about',
            'locale' => 'hu',
            'blocks_translated' => 5,
            'provider' => 'deepl',
            'draft' => true,
        ]);

    $target = $pages->find($translated['structuredContent']['page_id']);
    expect($target)
        ->not
        ->toBeNull()
        ->and($target?->status)
        ->toBe('draft')
        ->and($target?->title)
        ->toBe('Rólunk')
        ->and($blocks->value($target->scope(), 'headline', draft: false))
        ->toBeNull()
        ->and($blocks->value($target->scope(), 'headline', draft: true))
        ->toBe('Helló világ');

    $logs = get(AuditLog::class)->list(action: 'ai_translate.page');
    expect($logs['total'])->toBe(1)->and($logs['items'][0]['user_id'])->toBe($user['id']);
});

it('returns clean MCP tool errors for missing pages, invalid locales, and provider failures without leaking keys', function () {
    $source = $this->richSourcePage();
    $call = fn (array $args): array => $this->mcpRpc([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'translate_page', 'arguments' => $args],
    ])['result'];

    expect($call(['page_id' => 99_999, 'target_locale' => 'hu'])['isError'])->toBeTrue();

    $unconfigured = $call(['page_id' => (int) $source->id, 'target_locale' => 'hu']);
    expect($unconfigured['isError'])->toBeTrue()->and($unconfigured['content'][0]['text'])->toContain('not configured');

    $secret = $this->configureDeepL(':fx');
    expect($call(['page_id' => (int) $source->id, 'target_locale' => 'fr'])['isError'])->toBeTrue();

    $failingHttp = $this->fakeHttp();
    $failingHttp->respond('api-free.deepl.com/v2/translate', '{"message":"Forbidden"}', status: 403);
    $failed = $call(['page_id' => (int) $source->id, 'target_locale' => 'hu']);
    expect($failed['isError'])
        ->toBeTrue()
        ->and($failed['content'][0]['text'])
        ->toContain('HTTP 403')
        ->not->toContain($secret);
});
