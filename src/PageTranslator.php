<?php

declare(strict_types=1);

namespace Lapis\AiTranslate;

use InvalidArgumentException;
use Lapis\Audit\AuditLog;
use Lapis\Content\BlockRepository;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\LapisConfig;
use Lapis\Validation\ValueType;
use RuntimeException;

use function array_key_exists;
use function json_decode;
use function trim;

/**
 * Translates a page and its blocks into a target locale as unpublished drafts.
 *
 * Never auto-publishes: new target pages are created as drafts in the same
 * translation group, and existing target pages only receive draft block updates
 * so editors can inspect every change with Visual Diff before publishing.
 *
 * @phpstan-type SourceBlock array{name: string, type: string, value: mixed, translatable: bool}
 * @phpstan-type TranslationResult array{page_id: int, path: string, url: string, locale: string, blocks_translated: int, provider: string}
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect coordinates page validation, target resolution, block batching, draft saving, and audit logging.
final readonly class PageTranslator
{
    /** Page/block repositories, config, translator client, and audit log. */
    public function __construct(
        private PageRepository $pages,
        private BlockRepository $blocks,
        private LapisConfig $config,
        private Translator $translator,
        private AuditLog $audit,
    ) {}

    /**
     * Translates $source into $targetLocale, writing all translated blocks as drafts.
     *
     * @return TranslationResult
     *
     * @throws InvalidArgumentException when the page is not stored or the target locale is invalid
     * @throws RuntimeException when the translator is unconfigured or the provider fails
     */
    public function translate(Page $source, string $targetLocale, ?int $userId = null): array
    {
        $source = $this->validatedSource($source, $targetLocale);
        $translatorConfig = $this->translator->config();

        if (! $translatorConfig->isConfigured()) {
            throw new RuntimeException('AI Translate is not configured. Set DEEPL_API_KEY or AI_API_KEY in your .env file.');
        }

        $provider = (string) $translatorConfig->provider;
        [$strings, $hasTitle, $hasDescription, $sourceBlocks] = $this->prepareBatch($source);
        $translated = [] === $strings ? [] : $this->translator->translate($strings, $source->locale, $targetLocale, $translatorConfig);

        $cursor = 0;
        $translatedTitle = $hasTitle ? $this->take($translated, $cursor, $source->title) : $source->title;
        $translatedDescription = $hasDescription ? $this->take($translated, $cursor, $source->description) : $source->description;

        [$target, $created] = $this->resolveTargetPage($source, $targetLocale, $translatedTitle, $translatedDescription);
        $blocksTranslated = $this->writeTranslatedBlocks($target, $sourceBlocks, $translated, $cursor, $userId);

        if ($created) {
            $this->seedNonTextBlocks($target, $sourceBlocks, $userId);
        }

        $this->recordAudit($source, $target, $blocksTranslated, $provider, $userId);

        return [
            'page_id' => (int) $target->id,
            'path' => $target->path,
            'url' => $target->url(),
            'locale' => $target->locale,
            'blocks_translated' => $blocksTranslated,
            'provider' => $provider,
        ];
    }

    /**
     * Validates that the source page exists and the target locale is a configured different locale.
     *
     * @throws InvalidArgumentException
     */
    private function validatedSource(Page $source, string $targetLocale): Page
    {
        if (! $source->exists()) {
            throw new InvalidArgumentException('Only a stored page can be translated.');
        }

        $fresh = $this->pages->find((int) $source->id) ?? throw new InvalidArgumentException('Page not found.');

        if (! $this->config->hasLocale($targetLocale)) {
            throw new InvalidArgumentException("Unknown target locale '{$targetLocale}'.");
        }

        if ($targetLocale === $fresh->locale) {
            throw new InvalidArgumentException("Target locale '{$targetLocale}' matches the page's own locale.");
        }

        return $fresh;
    }

    /**
     * Loads the latest value of every block on $source and builds one ordered batch of translatable strings.
     *
     * @return array{0: list<string>, 1: bool, 2: bool, 3: list<SourceBlock>}
     */
    private function prepareBatch(Page $source): array
    {
        $strings = [];
        $hasTitle = '' !== trim($source->title);

        if ($hasTitle) {
            $strings[] = $source->title;
        }

        $hasDescription = '' !== trim($source->description);

        if ($hasDescription) {
            $strings[] = $source->description;
        }

        $rows = $this->pages->blocksForScopes([$source->scope()])[$source->scope()] ?? [];
        $loaded = [];

        foreach ($rows as $row) {
            $raw = ValueType::yes($row['has_draft']) ? $row['draft'] : $row['value'];

            if (null === $raw) {
                continue;
            }

            /** @var mixed $decoded */
            $decoded = json_decode($raw, associative: true);
            $translatable = BlockTextWalker::collect($row['type'], $decoded, $strings);
            $loaded[] = [
                'name' => $row['name'],
                'type' => $row['type'],
                'value' => $decoded,
                'translatable' => $translatable,
            ];
        }

        return [$strings, $hasTitle, $hasDescription, $loaded];
    }

    /**
     * Finds the existing target translation or creates a new draft translation in the same group.
     *
     * @return array{0: Page, 1: bool} [target page, whether it was newly created]
     *
     * @throws InvalidArgumentException
     */
    private function resolveTargetPage(Page $source, string $targetLocale, string $translatedTitle, string $translatedDescription): array
    {
        $translations = $this->pages->translations($source);

        if (array_key_exists($targetLocale, $translations)) {
            return [$this->updateDraftMetadata($translations[$targetLocale], $translatedTitle, $translatedDescription), false];
        }

        $occupant = $this->pages->findByPath($source->path, $targetLocale);

        if (null !== $occupant) {
            $this->pages->linkTranslations($source, $occupant);
            $reloaded = $this->pages->find((int) $occupant->id) ?? $occupant;

            return [$this->updateDraftMetadata($reloaded, $translatedTitle, $translatedDescription), false];
        }

        $created = $this->pages->duplicateToLocale(
            $source,
            $targetLocale,
            path: $source->path,
            title: $translatedTitle,
            copyBlocks: false,
        );

        if ($translatedDescription !== $created->description) {
            $created = $this->pages->update($created, ['description' => $translatedDescription]);
        }

        return [$created, true];
    }

    /**
     * Updates title/description only on draft pages so live published metadata is never overwritten.
     *
     * @throws InvalidArgumentException
     */
    private function updateDraftMetadata(Page $target, string $title, string $description): Page
    {
        if ($target->isPublished()) {
            return $target;
        }

        $changes = [];

        if ($title !== $target->title) {
            $changes['title'] = $title;
        }

        if ($description !== $target->description) {
            $changes['description'] = $description;
        }

        return [] === $changes ? $target : $this->pages->update($target, $changes);
    }

    /**
     * Writes every translated block to the target page as a draft via BlockRepository::saveDraft().
     *
     * @param list<SourceBlock> $sourceBlocks
     * @param list<string> $translated
     */
    private function writeTranslatedBlocks(Page $target, array $sourceBlocks, array $translated, int &$cursor, ?int $userId): int
    {
        $translatedCount = 0;
        $scope = $target->scope();

        foreach ($sourceBlocks as $block) {
            if (! $block['translatable']) {
                continue;
            }

            /** @var mixed $updatedValue */
            $updatedValue = BlockTextWalker::apply($block['type'], $block['value'], $translated, $cursor);
            $this->blocks->saveDraft($scope, $block['name'], $block['type'], $updatedValue, $userId);
            $translatedCount++;
        }

        return $translatedCount;
    }

    /**
     * Copies structural/non-text blocks (e.g. repeat order, images without alt) as drafts into a newly created page.
     *
     * @param list<SourceBlock> $sourceBlocks
     */
    private function seedNonTextBlocks(Page $target, array $sourceBlocks, ?int $userId): void
    {
        $scope = $target->scope();

        foreach ($sourceBlocks as $block) {
            if ($block['translatable']) {
                continue;
            }

            $this->blocks->saveDraft($scope, $block['name'], $block['type'], $block['value'], $userId);
        }
    }

    /** Records an `ai_translate.page` entry in the Lapis audit log. */
    private function recordAudit(Page $source, Page $target, int $blocksTranslated, string $provider, ?int $userId): void
    {
        $this->audit->record(
            action: 'ai_translate.page',
            subject: $target->title,
            url: $target->url(),
            detail: [
                'source_page_id' => $source->id,
                'target_page_id' => $target->id,
                'source_locale' => $source->locale,
                'target_locale' => $target->locale,
                'blocks_translated' => $blocksTranslated,
                'provider' => $provider,
            ],
            userId: $userId,
        );
    }

    /**
     * Reads one translated string from the batch and advances $cursor.
     *
     * @param list<string> $translated
     */
    private function take(array $translated, int &$cursor, string $fallback): string
    {
        $value = $translated[$cursor] ?? $fallback;
        $cursor++;

        return $value;
    }
}
