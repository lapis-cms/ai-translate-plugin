<?php

declare(strict_types=1);

use Lapis\AiTranslate\PageTranslator;
use Lapis\AiTranslate\Translator;
use Lapis\AiTranslate\TranslatorConfig;
use Lapis\Audit\AuditLog;
use Lapis\Content\BlockRepository;
use Lapis\Content\PageRepository;
use Symfony\Component\Yaml\Yaml;
use Tempest\Http\Status;

use function Tempest\Container\get;

it('is discovered by Lapis', function () {
    $this->assertPluginLoaded('ai-translate');
});

it('resolves DeepL free (:fx), DeepL Pro, OpenAI-compatible, and explicit provider from env', function () {
    expect(TranslatorConfig::fromEnv()->isConfigured())->toBeFalse();

    $freeKey = $this->configureDeepL(':fx');
    $free = TranslatorConfig::fromEnv();
    expect($free->isConfigured())
        ->toBeTrue()
        ->and($free->provider)
        ->toBe(TranslatorConfig::PROVIDER_DEEPL)
        ->and($free->apiUrl)
        ->toBe(TranslatorConfig::DEEPL_FREE_URL)
        ->and($free->__debugInfo())
        ->not->toHaveKey('apiKey');

    $this->configureDeepL(suffix: '');
    $pro = TranslatorConfig::fromEnv();
    expect($pro->provider)->toBe(TranslatorConfig::PROVIDER_DEEPL)->and($pro->apiUrl)->toBe(TranslatorConfig::DEEPL_PRO_URL);

    $aiKey = $this->configureOpenAi('https://llm.example/v1/chat/completions', 'gpt-4.1-mini');
    $openai = TranslatorConfig::fromEnv();
    expect($openai->provider)
        ->toBe(TranslatorConfig::PROVIDER_OPENAI)
        ->and($openai->apiUrl)
        ->toBe('https://llm.example/v1/chat/completions')
        ->and($openai->model)
        ->toBe('gpt-4.1-mini');

    // Explicit provider selection overrides default precedence when both keys exist.
    $this->withTranslateEnv([
        'DEEPL_API_KEY' => $freeKey,
        'AI_API_KEY' => $aiKey,
        'AI_TRANSLATE_PROVIDER' => 'openai',
    ]);
    $forced = TranslatorConfig::fromEnv();
    expect($forced->provider)
        ->toBe(TranslatorConfig::PROVIDER_OPENAI)
        ->and($forced->apiUrl)
        ->toBe(TranslatorConfig::OPENAI_DEFAULT_URL)
        ->and($forced->model)
        ->toBe(TranslatorConfig::OPENAI_DEFAULT_MODEL);
});

it('translates via DeepL free (:fx) and Pro endpoints with tag_handling html', function () {
    $freeKey = $this->configureDeepL(':fx');
    $http = $this->fakeHttp([
        'api-free.deepl.com/v2/translate' => json_encode([
            'translations' => [
                ['text' => 'Rólunk'],
                ['text' => '<p>Üdvözöljük a <a href="/contact">Lapis</a> oldalon.</p>'],
            ],
        ]),
    ]);

    $translated = get(Translator::class)->translate(['About us', '<p>Welcome to <a href="/contact">Lapis</a>.</p>'], 'en', 'hu');

    expect($translated)
        ->toBe(['Rólunk', '<p>Üdvözöljük a <a href="/contact">Lapis</a> oldalon.</p>'])
        ->and($http->posted)
        ->toHaveCount(1)
        ->and($http->posted[0]['url'])
        ->toBe(TranslatorConfig::DEEPL_FREE_URL)
        ->and($http->posted[0]['headers'])
        ->toBe(['Authorization' => "DeepL-Auth-Key {$freeKey}"])
        ->and($http->posted[0]['body'])
        ->toBe([
            'text' => ['About us', '<p>Welcome to <a href="/contact">Lapis</a>.</p>'],
            'target_lang' => 'HU',
            'tag_handling' => 'html',
            'source_lang' => 'EN',
        ]);

    $proKey = $this->configureDeepL(suffix: '');
    $proHttp = $this->fakeHttp([
        'api.deepl.com/v2/translate' => json_encode([
            'translations' => [
                ['text' => 'Über uns'],
            ],
        ]),
    ]);

    expect(get(Translator::class)->translate(['About us'], 'en', 'de'))
        ->toBe(['Über uns'])
        ->and($proHttp->posted[0]['url'])
        ->toBe(TranslatorConfig::DEEPL_PRO_URL)
        ->and($proHttp->posted[0]['headers'])
        ->toBe(['Authorization' => "DeepL-Auth-Key {$proKey}"]);
});

it('translates via an OpenAI-compatible provider while preserving HTML tags', function () {
    $apiKey = $this->configureOpenAi(model: 'gpt-4o-mini');

    $http = $this->fakeHttp([
        'api.openai.com/v1/chat/completions' => json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' =>
                            "```json\n"
                                . json_encode([
                                    'translations' => [
                                        'Üdvözöljük',
                                        '<p>Olvasson <a href="/docs">többet</a>.</p>',
                                    ],
                                ])
                                . "\n```",
                    ],
                ],
            ],
        ]),
    ]);

    $translated = get(Translator::class)->translate(['Welcome', '<p>Read <a href="/docs">more</a>.</p>'], 'en', 'hu');

    expect($translated)
        ->toBe(['Üdvözöljük', '<p>Olvasson <a href="/docs">többet</a>.</p>'])
        ->and($http->posted)
        ->toHaveCount(1)
        ->and($http->posted[0]['url'])
        ->toBe(TranslatorConfig::OPENAI_DEFAULT_URL)
        ->and($http->posted[0]['headers'])
        ->toBe(['Authorization' => "Bearer {$apiKey}"])
        ->and($http->posted[0]['body']['model'])
        ->toBe('gpt-4o-mini');
});

it('throws a clear error when unconfigured or when the provider fails without leaking API keys', function () {
    expect(static fn (): array => get(Translator::class)->translate(['Hello'], 'en', 'hu'))->toThrow(RuntimeException::class, 'not configured');

    $secret = $this->configureDeepL(':fx');
    $http = $this->fakeHttp();
    $http->respond('api-free.deepl.com/v2/translate', '{"message":"Forbidden"}', status: 403);

    $message = '';

    try {
        get(Translator::class)->translate(['Hello'], 'en', 'hu');
    } catch (RuntimeException $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->toContain('HTTP 403')->not->toContain($secret);
});

it('translates a full page into a draft translation in the same translation_group and records an audit log', function () {
    $this->configureDeepL(':fx');
    $pages = get(PageRepository::class);
    $blocks = get(BlockRepository::class);
    $source = $this->richSourcePage();

    // Order matches blocksForScopes ORDER BY name ASC: body, cta, features, headline, hero.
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

    $result = get(PageTranslator::class)->translate($source, 'hu');
    $reloadedSource = $pages->find((int) $source->id);
    $target = $pages->find($result['page_id']);

    expect($result)
        ->toBe([
            'page_id' => (int) $target?->id,
            'path' => 'about',
            'url' => '/hu/about',
            'locale' => 'hu',
            'blocks_translated' => 5,
            'provider' => 'deepl',
        ])
        ->and($target?->status)
        ->toBe('draft')
        ->and($target?->title)
        ->toBe('Rólunk')
        ->and($target?->description)
        ->toBe('Ismerd meg a csapatunkat.')
        ->and($target?->translationGroup)
        ->not
        ->toBeNull()
        ->and($target?->translationGroup)
        ->toBe($reloadedSource?->translationGroup);

    $targetScope = $target->scope();
    expect($blocks->hasDraft($targetScope, 'headline'))
        ->toBeTrue()
        ->and($blocks->value($targetScope, 'headline', draft: false))
        ->toBeNull()
        ->and($blocks->value($targetScope, 'headline', draft: true))
        ->toBe('Helló világ')
        ->and($blocks->value($targetScope, 'body', draft: true))
        ->toBe('<p>Látogasd meg <a href="/contact">az irodánkat</a> még ma.</p>')
        ->and($blocks->value($targetScope, 'cta', draft: true))
        ->toBe(['href' => '/contact', 'label' => 'Lépj kapcsolatba', 'newTab' => false])
        ->and($blocks->value($targetScope, 'hero', draft: true))
        ->toBe(['src' => '/uploads/team.jpg', 'alt' => 'A csapatunk'])
        ->and($blocks->value($targetScope, 'features', draft: true))
        ->toBe([
            [
                'id' => 'f1',
                'title' => 'Gyors beállítás',
                'summary' => '<p><strong>Percek</strong> alatt kész.</p>',
                'url' => 'https://lapis-cms.dev/docs',
                'image' => '/uploads/fast.png',
            ],
        ]);

    $logs = get(AuditLog::class)->list(action: 'ai_translate.page');
    expect($logs['total'])
        ->toBe(1)
        ->and($logs['items'][0]['detail'])
        ->toMatchArray([
            'source_page_id' => $source->id,
            'target_page_id' => $target->id,
            'source_locale' => 'en',
            'target_locale' => 'hu',
            'blocks_translated' => 5,
            'provider' => 'deepl',
        ]);
});

it('updates only drafts on an existing published target page, leaving live published content untouched', function () {
    $this->configureDeepL(':fx');

    $pages = get(PageRepository::class);
    $blocks = get(BlockRepository::class);

    $source = $pages->create('services', 'Services', status: 'published', description: 'What we build.', locale: 'en');
    $blocks->saveDraft($source->scope(), 'intro', 'text', 'Updated English intro');
    $blocks->publish([$source->scope()]);

    $existingTarget = $pages->duplicateToLocale($source, 'de', title: 'Leistungen (Live)', copyBlocks: false);
    $existingTarget = $pages->update($existingTarget, ['status' => 'published', 'description' => 'Live Beschreibung']);
    $blocks->saveDraft($existingTarget->scope(), 'intro', 'text', 'Alter Live-Text');
    $blocks->publish([$existingTarget->scope()]);

    $this->fakeHttp([
        'api-free.deepl.com/v2/translate' => json_encode([
            'translations' => [
                ['text' => 'Dienstleistungen'],
                ['text' => 'Was wir bauen.'],
                ['text' => 'Aktualisierte deutsche Einleitung'],
            ],
        ]),
    ]);

    $result = get(PageTranslator::class)->translate($source, 'de');
    $reloadedTarget = $pages->find((int) $existingTarget->id);

    expect($result['page_id'])
        ->toBe((int) $existingTarget->id)
        ->and($result['blocks_translated'])
        ->toBe(1)
        ->and($reloadedTarget?->status)
        ->toBe('published')
        ->and($reloadedTarget?->title)
        ->toBe('Leistungen (Live)')
        ->and($reloadedTarget?->description)
        ->toBe('Live Beschreibung')
        ->and($blocks->value($existingTarget->scope(), 'intro', draft: false))
        ->toBe('Alter Live-Text')
        ->and($blocks->hasDraft($existingTarget->scope(), 'intro'))
        ->toBeTrue()
        ->and($blocks->value($existingTarget->scope(), 'intro', draft: true))
        ->toBe('Aktualisierte deutsche Einleitung');
});

it('exposes configuration status and locales to editor state without leaking API keys', function () {
    $this->actingAsEditor();

    $unconfigured = $this->editorState('/');
    expect($unconfigured['plugins']['ai-translate'])->toBe([
        'title' => 'AI Translate',
        'configured' => false,
        'provider' => null,
        'locales' => ['en' => 'English', 'hu' => 'Magyar', 'de' => 'Deutsch'],
    ]);

    $secret = $this->configureDeepL(':fx');
    $configured = $this->editorState('/');
    $json = (string) json_encode($configured);

    expect($configured['plugins']['ai-translate'])
        ->toBe([
            'title' => 'AI Translate',
            'configured' => true,
            'provider' => 'deepl',
            'locales' => ['en' => 'English', 'hu' => 'Magyar', 'de' => 'Deutsch'],
        ])
        ->and($json)
        ->not->toContain($secret);
});

it('protects POST /_lapis/api/ai-translate/page with editor auth and CSRF token and translates pages', function () {
    $source = get(PageRepository::class)->create('contact', 'Contact', status: 'published', locale: 'en');
    get(BlockRepository::class)->saveDraft($source->scope(), 'lead', 'text', 'Write to us');
    get(BlockRepository::class)->publish([$source->scope()]);

    // Unauthenticated guest -> 401
    $this->http
        ->post('/_lapis/api/ai-translate/page', ['page_id' => $source->id, 'target_locale' => 'hu'])
        ->assertStatus(Status::UNAUTHORIZED);

    // Authenticated editor without CSRF token -> 403
    $this->actingAsEditor();
    $this
        ->api()
        ->post('ai-translate/page', ['page_id' => $source->id, 'target_locale' => 'hu'], withToken: false)
        ->assertStatus(Status::FORBIDDEN);

    // Unconfigured provider -> 422
    $this
        ->api()
        ->post('ai-translate/page', ['page_id' => $source->id, 'target_locale' => 'hu'])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT)
        ->assertJsonContains(['ok' => false]);

    // Missing page -> 404
    $this
        ->api()
        ->post('ai-translate/page', ['page_id' => 99_999, 'target_locale' => 'hu'])
        ->assertStatus(Status::NOT_FOUND);

    // Configured provider -> 200 and draft translation created
    $this->configureOpenAi();
    $this->fakeHttp([
        'api.openai.com/v1/chat/completions' => json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => json_encode([
                            'translations' => ['Kapcsolat', 'Írj nekünk'],
                        ]),
                    ],
                ],
            ],
        ]),
    ]);

    $response = $this->api()->post('ai-translate/page', ['page_id' => $source->id, 'target_locale' => 'hu']);
    $response
        ->assertOk()
        ->assertJsonContains([
            'ok' => true,
            'path' => 'contact',
            'url' => '/hu/contact',
            'locale' => 'hu',
            'blocks_translated' => 1,
            'provider' => 'openai',
        ]);

    $huPage = get(PageRepository::class)->findByPath('contact', 'hu');
    expect($huPage)
        ->not
        ->toBeNull()
        ->and($huPage?->status)
        ->toBe('draft')
        ->and($huPage?->title)
        ->toBe('Kapcsolat')
        ->and(get(BlockRepository::class)->value($huPage->scope(), 'lead', draft: true))
        ->toBe('Írj nekünk');
});

it('translates pages from the CLI via translate:page with optional --source', function () {
    $this->configureDeepL(':fx');

    $pages = get(PageRepository::class);
    $blocks = get(BlockRepository::class);
    $enPage = $pages->create('pricing', 'Pricing', status: 'published', locale: 'en');
    $blocks->saveDraft($enPage->scope(), 'summary', 'text', 'Simple plans');
    $blocks->publish([$enPage->scope()]);

    $this->fakeHttp([
        'api-free.deepl.com/v2/translate' => json_encode([
            'translations' => [
                ['text' => 'Árazás'],
                ['text' => 'Egyszerű csomagok'],
            ],
        ]),
    ]);

    $this->console
        ->call('translate:page pricing hu')
        ->assertSuccess()
        ->assertContains('1 block(s)')
        ->assertContains('/hu/pricing');

    $huPage = $pages->findByPath('pricing', 'hu');
    expect($huPage)->not->toBeNull()->and($huPage?->title)->toBe('Árazás');

    // Translate from Hungarian (--source=hu) into German
    $this->fakeHttp([
        'api-free.deepl.com/v2/translate' => json_encode([
            'translations' => [
                ['text' => 'Preise'],
                ['text' => 'Einfache Pakete'],
            ],
        ]),
    ]);

    $this->console
        ->call('translate:page pricing de --source=hu')
        ->assertSuccess()
        ->assertContains('/de/pricing');

    $dePage = $pages->findByPath('pricing', 'de');
    expect($dePage)
        ->not
        ->toBeNull()
        ->and($dePage?->status)
        ->toBe('draft')
        ->and($dePage?->title)
        ->toBe('Preise')
        ->and($blocks->value($dePage->scope(), 'summary', draft: true))
        ->toBe('Einfache Pakete');

    $this->console->call('translate:page nonexistent hu')->assertError();

    $this->clearTranslateEnv();
    $this->console->call('translate:page pricing hu')->assertError();
});

it('translates nested sections payloads while preserving structural order lists and URLs', function () {
    $this->configureDeepL(':fx');

    $pages = get(PageRepository::class);
    $blocks = get(BlockRepository::class);
    $source = $pages->create('landing', 'Landing', status: 'published', locale: 'en');
    $scope = $source->scope();

    $blocks->saveDraft($scope, 'layout', 'sections', [['id' => 's1', 'type' => 'hero']]);
    $blocks->saveDraft($scope, 'layout.s1.heading', 'text', 'Launch faster');
    $blocks->saveDraft($scope, 'cards', 'sections', [
        [
            'id' => 'c1',
            'type' => 'feature',
            'title' => 'Zero dependencies',
            'ctaUrl' => '/features',
            'icon' => '/uploads/bolt.svg',
        ],
    ]);
    $blocks->publish([$scope]);

    $this->fakeHttp([
        'api-free.deepl.com/v2/translate' => json_encode([
            'translations' => [
                ['text' => 'Nyitólap'],
                ['text' => 'Nulla függőség'],
                ['text' => 'Indulj gyorsabban'],
            ],
        ]),
    ]);

    $result = get(PageTranslator::class)->translate($source, 'hu');
    $targetScope = "page:{$result['page_id']}";

    expect($result['blocks_translated'])
        ->toBe(2)
        ->and($blocks->value($targetScope, 'layout', draft: true))
        ->toBe([['id' => 's1', 'type' => 'hero']])
        ->and($blocks->value($targetScope, 'layout.s1.heading', draft: true))
        ->toBe('Indulj gyorsabban')
        ->and($blocks->value($targetScope, 'cards', draft: true))
        ->toBe([
            [
                'id' => 'c1',
                'type' => 'feature',
                'title' => 'Nulla függőség',
                'ctaUrl' => '/features',
                'icon' => '/uploads/bolt.svg',
            ],
        ]);
});

it('keeps English and Hungarian translation files in exact key parity', function () {
    $en = Yaml::parseFile(__DIR__ . '/../lang/messages.en.yml');
    $hu = Yaml::parseFile(__DIR__ . '/../lang/messages.hu.yml');

    expect($en)
        ->toBeArray()
        ->and($hu)
        ->toBeArray()
        ->and(array_keys($en['ai_translate']))
        ->toBe(array_keys($hu['ai_translate']));
});
