<?php

declare(strict_types=1);

namespace Lapis\AiTranslate;

use Lapis\Events\EditorStateBuilding;
use Lapis\LapisConfig;
use Tempest\EventBus\EventHandler;

/**
 * Exposes AI Translate availability, active provider name, and configured locales
 * to the editor UI via `lapis.plugin('ai-translate')`. Never exposes API keys.
 */
final readonly class AddTranslateToEditor
{
    /** Site configuration and translator client. */
    public function __construct(
        private LapisConfig $config,
        private Translator $translator,
    ) {}

    /** Injects safe translation plugin metadata into the editor state. */
    #[EventHandler]
    public function __invoke(EditorStateBuilding $event): void
    {
        $translatorConfig = $this->translator->config();

        $event->plugin('ai-translate', [
            'configured' => $translatorConfig->isConfigured(),
            'provider' => $translatorConfig->provider,
            'locales' => $this->config->activeLocales(),
        ]);
    }
}
