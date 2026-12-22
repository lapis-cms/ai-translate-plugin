<?php

declare(strict_types=1);

namespace Lapis\AiTranslate;

use function array_any;
use function array_diff_key;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function str_starts_with;
use function strtolower;
use function trim;

/**
 * Classifies keys and leaf values inside nested repeat/sections payloads so structural IDs,
 * URLs, image paths, and technical metadata are preserved untouched during translation.
 */
final class BlockFieldFilter
{
    /** Object keys inside nested repeat/sections JSON that hold technical or structural values. */
    private const array SKIP_KEYS = [
        'id',
        'type',
        'slug',
        'href',
        'url',
        'src',
        'image',
        'img',
        'photo',
        'icon',
        'avatar',
        'thumbnail',
        'file',
        'path',
        'target',
        'rel',
        'class',
        'style',
        'color',
        'bg',
        'email',
        'phone',
        'tel',
        'locale',
        'lang',
        'status',
        'newtab',
        'new_tab',
        'rotate',
        'crop',
        'date',
        'time',
        'key',
        'code',
        'variant',
        'layout',
        'template',
        'align',
        'fit',
        'size',
        'width',
        'height',
    ];

    /** Prefixes that identify URLs, anchors, or relative paths rather than prose. */
    private const array NON_TEXT_PREFIXES = ['http://', 'https://', 'mailto:', 'tel:', '//', '/', '#'];

    /**
     * Whether a repeat/sections value is purely a Lapis order list (`['a1', 'b2']` or `[['id' => 's1', 'type' => 'hero']]`).
     *
     * @param array<array-key, mixed> $items
     */
    public static function isStructuralOrderList(array $items): bool
    {
        if ([] === $items) {
            return true;
        }

        $allIds = true;
        $allDescriptors = true;

        /** @var mixed $item */
        foreach ($items as $item) {
            $isId = is_string($item) && 1 === preg_match('/^[a-z0-9]{1,16}$/', $item);
            $isDescriptor = is_array($item) && [] !== $item && [] === array_diff_key($item, ['id' => true, 'type' => true]);

            $allIds = $allIds && $isId;
            $allDescriptors = $allDescriptors && $isDescriptor;
        }

        return $allIds || $allDescriptors;
    }

    /** Whether a nested object key holds a technical identifier, URL, path, or media reference. */
    public static function isSkippedKey(string $key): bool
    {
        $lower = strtolower($key);

        if (in_array($lower, self::SKIP_KEYS, strict: true)) {
            return true;
        }

        $snakeMatch = 1 === preg_match('/(?:^|_)(?:url|href|src|path|id|image|img|photo|icon|file|slug|class|color|key|type|email)$/', $lower);
        $camelMatch = 1 === preg_match('/(?:Url|Href|Src|Path|Id|Image|Img|Photo|Icon|File|Slug|Class|Color)$/', $key);

        return $snakeMatch || $camelMatch;
    }

    /** Whether a string leaf looks like human-readable copy rather than a URL, path, asset, or number. */
    public static function isTranslatableString(string $value): bool
    {
        $trimmed = trim($value);

        if ('' === $trimmed || self::hasNonTextPrefix(strtolower($trimmed))) {
            return false;
        }

        $isAsset = 1 === preg_match('/\.(?:jpe?g|png|gif|webp|avif|svg|pdf|mp4|webm|css|js|ico|woff2?)(?:[?#].*)?$/i', $trimmed);
        $isNumeric = 1 === preg_match('/^[0-9.,:%+\-\/\s]+$/', $trimmed);
        $isEmail = 1 === preg_match('/^[^\s@]+@[^\s@]+\.[^\s@]+$/', $trimmed);

        return ! $isAsset && ! $isNumeric && ! $isEmail;
    }

    /**
     * Whether a lowercased string starts with a URL, path, or anchor prefix.
     *
     * @pure
     */
    private static function hasNonTextPrefix(string $lower): bool
    {
        return array_any(self::NON_TEXT_PREFIXES, static fn (string $prefix): bool => str_starts_with($lower, $prefix));
    }
}
