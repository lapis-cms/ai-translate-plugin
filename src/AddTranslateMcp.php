<?php

declare(strict_types=1);

namespace Lapis\AiTranslate;

use InvalidArgumentException;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\Events\McpRegistering;
use Lapis\LapisConfig;
use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpException;
use Lapis\Mcp\McpTool;
use RuntimeException;
use Tempest\EventBus\EventHandler;

use function array_diff;
use function array_keys;
use function array_map;
use function array_values;
use function is_int;
use function is_numeric;
use function is_string;
use function trim;

/**
 * Registers AI Translate MCP tools (`translate_status`, `translate_page`) when
 * Lapis assembles its MCP server registry. Never exposes API keys and always
 * writes translations as unpublished drafts attributed to the calling user.
 *
 * @internal
 */
final readonly class AddTranslateMcp
{
    /** Site config, translator client, page repository, and page translation service. */
    public function __construct(
        private LapisConfig $config,
        private Translator $translator,
        private PageRepository $pages,
        private PageTranslator $pageTranslator,
    ) {}

    /** Registers AI translation tools on the MCP server. */
    #[EventHandler]
    public function __invoke(McpRegistering $event): void
    {
        $event->tool(new McpTool(
            name: 'translate_status',
            description: 'Returns AI Translate configuration status, active provider name (never API keys), configured locales, and stored pages with missing linked translations.',
            properties: [],
            required: [],
            handler: $this->status(...),
            readOnly: true,
            idempotent: true,
        ));

        $event->tool(new McpTool(
            name: 'translate_page',
            description: 'Translates a stored page and its blocks into a target locale as an unpublished draft (never auto-publishes).',
            properties: [
                'page_id' => ['type' => 'integer', 'description' => 'Numeric ID of the stored source page to translate.'],
                'target_locale' => ['type' => 'string', 'description' => 'Target locale code configured in lapis.config.php (e.g. "hu", "de").'],
            ],
            required: ['page_id', 'target_locale'],
            handler: $this->translatePage(...),
            readOnly: false,
            destructive: false,
            idempotent: false,
        ));
    }

    /**
     * Reports provider availability (without secrets), configured locales, and missing translations per page.
     *
     * @return array<string, mixed>
     */
    private function status(): array
    {
        $translatorConfig = $this->translator->config();
        $locales = $this->config->activeLocales();
        $storedPages = $this->pages->query(includeDrafts: true, order: 'path', locale: 'all');

        return [
            'configured' => $translatorConfig->isConfigured(),
            'provider' => $translatorConfig->provider,
            'default_locale' => $this->config->locale,
            'locales' => $locales,
            'multilingual' => $this->config->isMultilingual(),
            'pages' => self::summarizePages($storedPages, array_keys($locales)),
        ];
    }

    /**
     * Translates a stored page into an unpublished draft in $targetLocale, attributed to `$ctx->userId`.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws McpException when the page is missing, arguments are invalid, or translation fails
     */
    private function translatePage(array $args, McpContext $ctx): array
    {
        $pageId = self::requiredInt($args, 'page_id');
        $targetLocale = self::requiredString($args, 'target_locale');
        $page = $this->pages->find($pageId);

        if (null === $page) {
            throw McpException::tool("Page {$pageId} not found.");
        }

        try {
            $result = $this->pageTranslator->translate($page, $targetLocale, $ctx->userId);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            throw McpException::tool($exception->getMessage());
        }

        return [
            ...$result,
            'draft' => true,
        ];
    }

    /**
     * Summarizes stored pages along with target locales missing a linked translation.
     *
     * @param list<Page> $pages
     * @param list<string> $localeCodes
     * @return list<array{id: int, path: string, title: string, locale: string, status: string, missing_locales: list<string>}>
     */
    private static function summarizePages(array $pages, array $localeCodes): array
    {
        $groups = self::indexGroupLocales($pages);

        return array_map(
            /** @return array{id: int, path: string, title: string, locale: string, status: string, missing_locales: list<string>} */
            static function (Page $page) use ($groups, $localeCodes): array {
                $present = null === $page->translationGroup ? [$page->locale] : array_keys($groups[$page->translationGroup] ?? [$page->locale => true]);

                return [
                    'id' => (int) $page->id,
                    'path' => $page->path,
                    'title' => $page->title,
                    'locale' => $page->locale,
                    'status' => $page->status,
                    'missing_locales' => array_values(array_diff($localeCodes, $present)),
                ];
            },
            $pages,
        );
    }

    /**
     * Maps each translation group UUID to the set of locale codes present in that group.
     *
     * @param list<Page> $pages
     * @return array<string, array<string, true>>
     */
    private static function indexGroupLocales(array $pages): array
    {
        $groups = [];

        foreach ($pages as $page) {
            if (null === $page->translationGroup) {
                continue;
            }

            $groups[$page->translationGroup][$page->locale] = true;
        }

        return $groups;
    }

    /**
     * Extracts a required non-empty string argument.
     *
     * @param array<string, mixed> $args
     * @throws McpException when the argument is missing or blank
     */
    private static function requiredString(array $args, string $key): string
    {
        /** @var mixed $raw */
        $raw = $args[$key] ?? null;

        if (! is_string($raw) || '' === trim($raw)) {
            throw McpException::tool("Missing required string argument '{$key}'.");
        }

        return trim($raw);
    }

    /**
     * Extracts a required positive integer argument.
     *
     * @param array<string, mixed> $args
     * @throws McpException when the argument is missing or not a positive integer
     */
    private static function requiredInt(array $args, string $key): int
    {
        /** @var mixed $raw */
        $raw = $args[$key] ?? null;
        $valid = is_int($raw) || is_numeric($raw);

        if (! $valid || (int) $raw <= 0) {
            throw McpException::tool("Argument '{$key}' must be a positive integer.");
        }

        return (int) $raw;
    }
}
