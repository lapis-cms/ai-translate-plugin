<?php

declare(strict_types=1);

namespace Lapis\AiTranslate;

use Lapis\Assets\HttpFetcher;
use RuntimeException;

use function array_chunk;
use function array_merge;
use function array_values;
use function count;
use function explode;
use function is_array;
use function is_string;
use function strtoupper;
use function trim;

/**
 * Translates batches via DeepL's v2 JSON API with `tag_handling: 'html'`.
 */
final readonly class DeepLDriver
{
    /** Maximum strings sent per DeepL batch request. */
    private const int BATCH_SIZE = 50;

    /** The HTTP client used for outbound DeepL requests. */
    public function __construct(
        private HttpFetcher $http,
    ) {}

    /**
     * Translates a batch of strings via DeepL.
     *
     * @param list<string> $texts
     *
     * @return list<string>
     *
     * @throws RuntimeException when DeepL is unreachable or returns an invalid payload
     */
    public function translate(array $texts, string $sourceLocale, string $targetLocale, TranslatorConfig $config): array
    {
        $batches = [];

        foreach (array_chunk($texts, self::BATCH_SIZE) as $chunk) {
            $payload = [
                'text' => array_values($chunk),
                'target_lang' => strtoupper(trim($targetLocale)),
                'tag_handling' => 'html',
            ];

            if ('' !== trim($sourceLocale)) {
                $payload['source_lang'] = strtoupper(explode('-', trim($sourceLocale), limit: 2)[0]);
            }

            $result = $this->http->postJson($config->apiUrl, $payload, [
                'Authorization' => "DeepL-Auth-Key {$config->apiKey}",
            ]);

            if (! $result->ok()) {
                $detail = 0 === $result->status ? 'could not reach provider.' : "HTTP {$result->status}.";

                throw new RuntimeException("DeepL translation request failed: {$detail}");
            }

            $batches[] = self::parseResponse($result->json(), count($chunk));
        }

        return array_merge(...$batches);
    }

    /**
     * Extracts translated strings from a DeepL JSON response.
     *
     * @param array<array-key, mixed>|null $json
     *
     * @return list<string>
     *
     * @throws RuntimeException
     */
    private static function parseResponse(?array $json, int $expectedCount): array
    {
        /** @var mixed $items */
        $items = is_array($json) ? $json['translations'] ?? null : null;

        if (! is_array($items) || count($items) !== $expectedCount) {
            throw new RuntimeException('DeepL returned an unexpected translation payload.');
        }

        $translated = [];

        /** @var mixed $item */
        foreach ($items as $item) {
            if (! is_array($item) || ! is_string($item['text'] ?? null)) {
                throw new RuntimeException('DeepL returned an invalid translation entry.');
            }

            $translated[] = $item['text'];
        }

        return $translated;
    }
}
