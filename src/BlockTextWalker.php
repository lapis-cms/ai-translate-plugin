<?php

declare(strict_types=1);

namespace Lapis\AiTranslate;

use Closure;

use function count;
use function is_array;
use function is_string;
use function trim;

/**
 * Walks Lapis block payloads (`text`, `richtext`, `link`, `image`, and nested
 * `repeat` / `sections` JSON) to collect and substitute translatable strings
 * in identical deterministic order.
 */
// @mago-expect lint:cyclomatic-complexity dispatches across Lapis block types (text, richtext, link, image, repeat, sections) and walks nested JSON payloads.
final class BlockTextWalker
{
    /**
     * Appends all translatable strings from a block value into $bucket.
     *
     * @param list<string> $bucket
     *
     * @return bool whether at least one string was collected from this block
     */
    public static function collect(string $type, mixed $value, array &$bucket): bool
    {
        $before = count($bucket);

        self::walk($type, $value, static function (string $text) use (&$bucket): string {
            $bucket[] = $text;

            return $text;
        });

        return count($bucket) > $before;
    }

    /**
     * Reconstructs a block value by substituting translated strings in the exact order collect() walked it.
     *
     * @param list<string> $translated
     */
    public static function apply(string $type, mixed $value, array $translated, int &$cursor): mixed
    {
        return self::walk($type, $value, static function (string $text) use ($translated, &$cursor): string {
            $replacement = $translated[$cursor] ?? $text;
            $cursor++;

            return $replacement;
        });
    }

    /** Single-field associative block types mapped to their translatable field name. */
    private const array FIELD_BLOCKS = ['link' => 'label', 'image' => 'alt'];

    /**
     * Traverses a block value and passes every translatable string through $visit.
     *
     * @param Closure(string): string $visit
     */
    private static function walk(string $type, mixed $value, Closure $visit): mixed
    {
        if (('text' === $type || 'richtext' === $type) && is_string($value) && '' !== trim($value)) {
            return $visit($value);
        }

        if (! is_array($value)) {
            return $value;
        }

        $field = self::FIELD_BLOCKS[$type] ?? null;

        if (null !== $field) {
            return self::visitField($value, $field, $visit);
        }

        $structured = 'repeat' === $type || 'sections' === $type;

        if (! $structured) {
            return $value;
        }

        $isOrderList = BlockFieldFilter::isStructuralOrderList($value);

        return $isOrderList ? $value : self::walkNested($value, $visit);
    }

    /**
     * Visits a single named text field inside an associative block payload (e.g. `label` or `alt`).
     *
     * @param array<array-key, mixed> $value
     * @param Closure(string): string $visit
     *
     * @return array<array-key, mixed>
     */
    private static function visitField(array $value, string $field, Closure $visit): array
    {
        /** @var mixed $text */
        $text = $value[$field] ?? null;

        if (is_string($text) && '' !== trim($text)) {
            $value[$field] = $visit($text);
        }

        return $value;
    }

    /**
     * Recursively visits translatable leaf strings inside nested repeat/sections arrays.
     *
     * @param array<array-key, mixed> $node
     * @param Closure(string): string $visit
     *
     * @return array<array-key, mixed>
     */
    private static function walkNested(array $node, Closure $visit): array
    {
        $result = [];

        /** @var mixed $item */
        foreach ($node as $key => $item) {
            $skipKey = is_string($key) && BlockFieldFilter::isSkippedKey($key);

            if ($skipKey) {
                $result[$key] = $item;

                continue;
            }

            if (is_array($item)) {
                $result[$key] = self::walkNested($item, $visit);

                continue;
            }

            $translatable = is_string($item) && BlockFieldFilter::isTranslatableString($item);
            $result[$key] = $translatable ? $visit($item) : $item;
        }

        return $result;
    }
}
