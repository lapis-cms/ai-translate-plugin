<?php

declare(strict_types=1);

namespace Lapis\AiTranslate;

use Lapis\Assets\HttpFetcher;
use RuntimeException;

/**
 * Zero-dependency translation client backed by Lapis's HttpFetcher.
 *
 * Delegates to DeepLDriver or OpenAiDriver based on TranslatorConfig::fromEnv().
 */
final readonly class Translator
{
    /** The HTTP client used for outbound translation requests. */
    public function __construct(
        private HttpFetcher $http,
    ) {}

    /** Resolves the active translator configuration from the environment. */
    public function config(): TranslatorConfig
    {
        return TranslatorConfig::fromEnv();
    }

    /**
     * Translates a list of plain text or HTML strings from $sourceLocale to $targetLocale.
     *
     * @param list<string> $texts
     *
     * @return list<string>
     *
     * @throws RuntimeException when unconfigured, unreachable, or the provider returns an invalid response
     */
    public function translate(array $texts, string $sourceLocale, string $targetLocale, ?TranslatorConfig $config = null): array
    {
        $resolved = $config ?? $this->config();

        if (! $resolved->isConfigured()) {
            throw new RuntimeException('AI Translate is not configured. Set DEEPL_API_KEY or AI_API_KEY in your .env file.');
        }

        if ([] === $texts) {
            return [];
        }

        return match ($resolved->provider) {
            TranslatorConfig::PROVIDER_DEEPL => new DeepLDriver($this->http)->translate($texts, $sourceLocale, $targetLocale, $resolved),
            TranslatorConfig::PROVIDER_OPENAI => new OpenAiDriver($this->http)->translate($texts, $sourceLocale, $targetLocale, $resolved),
            default => throw new RuntimeException('AI Translate provider is invalid. Use deepl or openai.'),
        };
    }
}
