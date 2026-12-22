<?php

declare(strict_types=1);

namespace Lapis\AiTranslate;

use SensitiveParameter;

use function is_string;
use function str_ends_with;
use function strtolower;
use function Tempest\env;
use function trim;

/**
 * Provider configuration resolved from environment variables.
 *
 * Supports DeepL (`DEEPL_API_KEY`, optional `DEEPL_API_URL`) and OpenAI-compatible
 * chat completion APIs (`AI_API_KEY`, optional `AI_API_URL`, `AI_MODEL`).
 */
final readonly class TranslatorConfig
{
    /** DeepL provider identifier. */
    public const string PROVIDER_DEEPL = 'deepl';

    /** OpenAI-compatible provider identifier. */
    public const string PROVIDER_OPENAI = 'openai';

    /** DeepL Free API endpoint (auto-selected when the key ends with `:fx`). */
    public const string DEEPL_FREE_URL = 'https://api-free.deepl.com/v2/translate';

    /** DeepL Pro API endpoint. */
    public const string DEEPL_PRO_URL = 'https://api.deepl.com/v2/translate';

    /** Default OpenAI-compatible chat completions endpoint. */
    public const string OPENAI_DEFAULT_URL = 'https://api.openai.com/v1/chat/completions';

    /** Default OpenAI-compatible model name. */
    public const string OPENAI_DEFAULT_MODEL = 'gpt-4o-mini';

    /** The resolved provider, secret API key, endpoint URL, and LLM model name. */
    public function __construct(
        public ?string $provider = null,
        #[SensitiveParameter]
        public string $apiKey = '',
        public string $apiUrl = '',
        public string $model = self::OPENAI_DEFAULT_MODEL,
    ) {}

    /**
     * Resolves provider settings from `.env` / environment variables.
     *
     * Prefers DeepL when `DEEPL_API_KEY` is set (or `AI_TRANSLATE_PROVIDER=deepl`),
     * otherwise falls back to OpenAI-compatible when `AI_API_KEY` is set.
     */
    public static function fromEnv(): self
    {
        $preferred = strtolower(trim(self::env('AI_TRANSLATE_PROVIDER') ?? ''));
        $deeplKey = self::env('DEEPL_API_KEY');
        $aiKey = self::env('AI_API_KEY');

        return match ($preferred) {
            self::PROVIDER_DEEPL => null === $deeplKey ? new self() : self::deepl($deeplKey, self::env('DEEPL_API_URL')),
            self::PROVIDER_OPENAI => null === $aiKey ? new self() : self::openai($aiKey, self::env('AI_API_URL'), self::env('AI_MODEL')),
            default => self::autoDetect($deeplKey, $aiKey),
        };
    }

    /** Builds a DeepL configuration, auto-detecting the `:fx` free endpoint when no URL is given. */
    public static function deepl(#[SensitiveParameter] string $apiKey, ?string $apiUrl = null): self
    {
        $trimmedKey = trim($apiKey);
        $trimmedUrl = trim((string) $apiUrl);
        $defaultUrl = str_ends_with($trimmedKey, ':fx') ? self::DEEPL_FREE_URL : self::DEEPL_PRO_URL;

        return new self(
            provider: self::PROVIDER_DEEPL,
            apiKey: $trimmedKey,
            apiUrl: '' === $trimmedUrl ? $defaultUrl : $trimmedUrl,
            model: '',
        );
    }

    /** Builds an OpenAI-compatible LLM configuration. */
    public static function openai(#[SensitiveParameter] string $apiKey, ?string $apiUrl = null, ?string $model = null): self
    {
        $trimmedUrl = trim((string) $apiUrl);
        $trimmedModel = trim((string) $model);

        return new self(
            provider: self::PROVIDER_OPENAI,
            apiKey: trim($apiKey),
            apiUrl: '' === $trimmedUrl ? self::OPENAI_DEFAULT_URL : $trimmedUrl,
            model: '' === $trimmedModel ? self::OPENAI_DEFAULT_MODEL : $trimmedModel,
        );
    }

    /**
     * Whether a translation provider and API key are configured.
     *
     * @mutation-free
     */
    public function isConfigured(): bool
    {
        return null !== $this->provider && '' !== $this->apiKey && '' !== $this->apiUrl;
    }

    /**
     * Redacts the API key when inspected in debug output.
     *
     * @return array{provider: ?string, configured: bool, apiUrl: string, model: string}
     *
     * @mutation-free
     */
    public function __debugInfo(): array
    {
        return [
            'provider' => $this->provider,
            'configured' => $this->isConfigured(),
            'apiUrl' => $this->apiUrl,
            'model' => $this->model,
        ];
    }

    /** Resolves DeepL first, then OpenAI-compatible when no explicit provider is chosen. */
    private static function autoDetect(#[SensitiveParameter] ?string $deeplKey, #[SensitiveParameter] ?string $aiKey): self
    {
        if (null !== $deeplKey) {
            return self::deepl($deeplKey, self::env('DEEPL_API_URL'));
        }

        if (null !== $aiKey) {
            return self::openai($aiKey, self::env('AI_API_URL'), self::env('AI_MODEL'));
        }

        return new self();
    }

    /** Reads a non-empty string environment variable, or null when absent/empty. */
    private static function env(string $name): ?string
    {
        /** @var mixed $value */
        $value = env($name);
        $trimmed = is_string($value) ? trim($value) : '';

        return '' === $trimmed ? null : $trimmed;
    }
}
