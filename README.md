# lapis/ai-translate

Draft-first AI translation plugin for [Lapis CMS](https://lapis-cms.dev). Translate any page—its title, description, `text`, `richtext`, `link` labels, `image` alt text, and nested `repeat` / `sections` content—into another configured locale using **DeepL** or any **OpenAI-compatible LLM**, with zero extra PHP or JS dependencies.

Every translation is written exclusively to **drafts** (`BlockRepository::saveDraft()`), never auto-published, so editors review all changes with Lapis's built-in Visual Diff before going live.

## Installation

```bash
composer require lapis/ai-translate
```

Make sure your site has multiple locales configured in `lapis.config.php`:

```php
return new LapisConfig(
    locale: 'en',
    locales: [
        'en' => 'English',
        'hu' => 'Magyar',
        'de' => 'Deutsch',
    ],
    linkTranslations: true,
);
```

## Configuration (`.env`)

Configure **either** DeepL or an OpenAI-compatible chat completions endpoint. API keys are read on the server only and are never exposed to the browser or written to logs.

### DeepL

```dotenv
# Free API keys ending in :fx automatically use https://api-free.deepl.com/v2/translate.
# Pro keys automatically use https://api.deepl.com/v2/translate.
DEEPL_API_KEY=your-deepl-key:fx

# Optional custom endpoint override
# DEEPL_API_URL=https://api-free.deepl.com/v2/translate
```

DeepL requests send `tag_handling: "html"` to preserve formatting, links, and inline tags.

### OpenAI-compatible LLM

Works with OpenAI, OpenRouter, Mistral, Ollama, or any OpenAI-compatible `/chat/completions` endpoint:

```dotenv
AI_API_KEY=sk-...

# Optional overrides (shown with defaults)
AI_API_URL=https://api.openai.com/v1/chat/completions
AI_MODEL=gpt-4o-mini
```

### Selecting a Provider Explicitly

If both `DEEPL_API_KEY` and `AI_API_KEY` are set, DeepL is selected by default. Force a specific provider with:

```dotenv
AI_TRANSLATE_PROVIDER=openai # or deepl
```

## Editor Usage

1. Open any saved page while signed in to the Lapis editor.
2. Open **More → AI Translate**.
3. Pick the target language and click **Translate into draft**.
4. Click **Open translated draft** to inspect the translated blocks with Visual Diff and publish when ready.

- If no translation exists in the target language yet, Lapis creates a new **draft** page in the same `translation_group`.
- If a translation already exists (even if published), only its block **drafts** are updated—live published content remains untouched until an editor publishes.
- Every translation records an `ai_translate.page` entry in the Lapis audit log.

## CLI Usage

```bash
./lapis translate:page <path> <target-locale> [--source=<locale>]
```

Examples:

```bash
# Translate /about from the site's default locale into Hungarian
./lapis translate:page about hu

# Translate the Hungarian /about page into German
./lapis translate:page about de --source=hu
```

## MCP Tools

When running on Lapis CMS 1.3+, the plugin automatically registers two tools via `Lapis\Events\McpRegistering`:

| Tool | Access | Description |
|---|---|---|
| `translate_status` | Read-only | Reports whether translation is configured, the active provider name (never API keys), configured locales, and stored pages with missing linked translations. |
| `translate_page` | Write (draft-only) | Translates a stored page (`page_id`, `target_locale`) into an unpublished draft attributed to the calling MCP user; never auto-publishes. |
