<?php

declare(strict_types=1);

namespace Lapis\AiTranslate\Tests;

use Lapis\Content\BlockRepository;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpServer;
use Lapis\Testing\LapisTestCase;
use Override;

use function bin2hex;
use function is_array;
use function json_decode;
use function json_encode;
use function putenv;
use function random_bytes;

/** The tests run on a small multilingual site (tests/site) with ai-translate installed. */
abstract class TestCase extends LapisTestCase
{
    /** Environment variable names managed during tests. */
    private const array ENV_KEYS = [
        'AI_TRANSLATE_PROVIDER',
        'DEEPL_API_KEY',
        'DEEPL_API_URL',
        'AI_API_KEY',
        'AI_API_URL',
        'AI_MODEL',
    ];

    /** The small site the tests run on. */
    protected ?string $siteRoot = __DIR__ . '/site';

    /** Clears translation provider env vars before each test so tests start unconfigured. */
    #[Override]
    protected function setUp(): void
    {
        $this->clearTranslateEnv();

        parent::setUp();
    }

    /** Restores clean environment variables after each test. */
    #[Override]
    protected function tearDown(): void
    {
        $this->clearTranslateEnv();

        parent::tearDown();
    }

    /** Configures a synthetic DeepL API key in env and returns it for header/redaction assertions. */
    protected function configureDeepL(string $suffix = ':fx', ?string $url = null): string
    {
        $credential = 'deepl-test-' . bin2hex(random_bytes(4)) . $suffix;
        $vars = ['DEEPL_API_KEY' => $credential];

        if (null !== $url) {
            $vars['DEEPL_API_URL'] = $url;
        }

        $this->withTranslateEnv($vars);

        return $credential;
    }

    /** Configures a synthetic OpenAI-compatible API key in env and returns it for assertions. */
    protected function configureOpenAi(?string $url = null, ?string $model = null): string
    {
        $credential = 'sk-test-' . bin2hex(random_bytes(4));
        $vars = ['AI_API_KEY' => $credential];

        if (null !== $url) {
            $vars['AI_API_URL'] = $url;
        }

        if (null !== $model) {
            $vars['AI_MODEL'] = $model;
        }

        $this->withTranslateEnv($vars);

        return $credential;
    }

    /**
     * Sets translation environment variables for the current test.
     *
     * @param array<string, string> $vars
     */
    protected function withTranslateEnv(array $vars): void
    {
        $this->clearTranslateEnv();

        foreach ($vars as $key => $value) {
            putenv("{$key}={$value}");
        }
    }

    /** Clears all AI Translate environment variables. */
    protected function clearTranslateEnv(): void
    {
        foreach (self::ENV_KEYS as $key) {
            putenv($key);
        }
    }

    /** Seeds a published English page containing text, richtext, link, image, and nested repeat blocks. */
    protected function richSourcePage(): Page
    {
        $pages = $this->container->get(PageRepository::class);
        $blocks = $this->container->get(BlockRepository::class);
        $source = $pages->create('about', 'About us', status: 'published', description: 'Meet our team.', locale: 'en');
        $scope = $source->scope();

        $blocks->saveDraft($scope, 'headline', 'text', 'Hello world');
        $blocks->saveDraft($scope, 'body', 'richtext', '<p>Visit <a href="/contact">our office</a> today.</p>');
        $blocks->saveDraft($scope, 'cta', 'link', ['href' => '/contact', 'label' => 'Get in touch', 'newTab' => false]);
        $blocks->saveDraft($scope, 'hero', 'image', ['src' => '/uploads/team.jpg', 'alt' => 'Our team']);
        $blocks->saveDraft($scope, 'features', 'repeat', [
            [
                'id' => 'f1',
                'title' => 'Fast setup',
                'summary' => '<p>Ready in <strong>minutes</strong>.</p>',
                'url' => 'https://lapis-cms.dev/docs',
                'image' => '/uploads/fast.png',
            ],
        ]);
        $blocks->publish([$scope]);

        return $source;
    }

    /**
     * Dispatches one JSON-RPC 2.0 payload through Lapis's MCP server and decodes the reply.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function mcpRpc(array $payload, ?McpContext $context = null): array
    {
        $server = $this->container->get(McpServer::class);
        $raw = (string) $server->handleMessage((string) json_encode($payload), $context);
        /** @var mixed $decoded */
        $decoded = json_decode($raw, associative: true);

        /** @var array<string, mixed> */
        return is_array($decoded) ? $decoded : [];
    }
}
