<?php

declare(strict_types=1);

namespace Lapis\AiTranslate;

use Lapis\Assets\HttpFetcher;
use RuntimeException;

use function array_chunk;
use function array_filter;
use function array_key_exists;
use function array_merge;
use function array_values;
use function count;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_replace;
use function trim;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Translates batches via an OpenAI-compatible chat completions endpoint while preserving HTML tags and tone.
 */
// @mago-expect lint:cyclomatic-complexity validates and unwraps nested OpenAI chat completion JSON responses safely.
final readonly class OpenAiDriver
{
    /** Maximum strings sent per chat completions batch request. */
    private const int BATCH_SIZE = 40;

    /** System instruction ensuring structured JSON output and verbatim HTML preservation. */
    private const string SYSTEM_PROMPT = 'You are a professional website translator. Translate every string in the provided JSON array from the source locale into the target locale. Preserve all HTML tags, attributes, links, placeholders, and natural tone verbatim. Return ONLY a JSON object with shape {"translations": [...]} containing the exact same number of strings in the exact same order.';

    /** The HTTP client used for outbound LLM requests. */
    public function __construct(
        private HttpFetcher $http,
    ) {}

    /**
     * Translates a batch of strings via an OpenAI-compatible chat completions endpoint.
     *
     * @param list<string> $texts
     *
     * @return list<string>
     *
     * @throws RuntimeException when the provider is unreachable or returns an invalid payload
     */
    public function translate(array $texts, string $sourceLocale, string $targetLocale, TranslatorConfig $config): array
    {
        $batches = [];

        foreach (array_chunk($texts, self::BATCH_SIZE) as $chunk) {
            $payload = [
                'model' => $config->model,
                'temperature' => 0.2,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                    ['role' => 'user', 'content' => self::userPayload($chunk, $sourceLocale, $targetLocale)],
                ],
            ];

            $result = $this->http->postJson($config->apiUrl, $payload, [
                'Authorization' => "Bearer {$config->apiKey}",
            ]);

            if (! $result->ok()) {
                $detail = 0 === $result->status ? 'could not reach provider.' : "HTTP {$result->status}.";

                throw new RuntimeException("OpenAI translation request failed: {$detail}");
            }

            $batches[] = self::parseResponse($result->json(), count($chunk));
        }

        return array_merge(...$batches);
    }

    /**
     * Encodes the batch translation request payload for the user message.
     *
     * @param list<string> $chunk
     */
    private static function userPayload(array $chunk, string $sourceLocale, string $targetLocale): string
    {
        return (string) json_encode(
            [
                'source_locale' => $sourceLocale,
                'target_locale' => $targetLocale,
                'texts' => array_values($chunk),
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * Extracts translated strings from an OpenAI-compatible chat completion JSON payload.
     *
     * @param array<array-key, mixed>|null $json
     *
     * @return list<string>
     *
     * @throws RuntimeException
     */
    private static function parseResponse(?array $json, int $expectedCount): array
    {
        $content = self::extractMessageContent($json);
        $cleaned = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', replacement: '', subject: trim($content)));

        /** @var mixed $decoded */
        $decoded = json_decode($cleaned, associative: true);

        if (! is_array($decoded)) {
            throw new RuntimeException('OpenAI-compatible provider did not return valid JSON.');
        }

        /** @var mixed $items */
        $items = array_key_exists('translations', $decoded) ? $decoded['translations'] : $decoded;
        $list = is_array($items) ? $items : [];
        $translated = array_values(array_filter($list, is_string(...)));

        if (! is_array($items) || count($translated) !== $expectedCount || count($translated) !== count($list)) {
            throw new RuntimeException('OpenAI-compatible provider returned a mismatched number of translations.');
        }

        return $translated;
    }

    /**
     * Reads `choices[0].message.content` from a chat completion payload.
     *
     * @param array<array-key, mixed>|null $json
     *
     * @throws RuntimeException
     */
    private static function extractMessageContent(?array $json): string
    {
        /** @var mixed $choices */
        $choices = $json['choices'] ?? null;
        /** @var mixed $first */
        $first = is_array($choices) ? $choices[0] ?? null : null;
        /** @var mixed $message */
        $message = is_array($first) ? $first['message'] ?? null : null;
        /** @var mixed $content */
        $content = is_array($message) ? $message['content'] ?? null : null;

        if (! is_string($content) || '' === trim($content)) {
            throw new RuntimeException('OpenAI-compatible provider returned an empty response.');
        }

        return $content;
    }
}
