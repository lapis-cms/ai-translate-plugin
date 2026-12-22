<?php

declare(strict_types=1);

namespace Lapis\AiTranslate;

use Lapis\Plugins\Extend;
use Lapis\Plugins\Plugin;
use Override;

/**
 * Translates pages into draft translations using DeepL or an OpenAI-compatible LLM,
 * from More → AI Translate in the editor or ./lapis translate:page on the CLI.
 */
final class AiTranslatePlugin implements Plugin
{
    /** The plugin's name: the key of `plugins:` in lapis.config.php. */
    #[Override]
    public function name(): string
    {
        return 'ai-translate';
    }

    /** Its name in `./lapis plugins`. */
    #[Override]
    public function title(): string
    {
        return 'AI Translate';
    }

    /** Registers the editor's AI Translate panel. */
    #[Override]
    public function register(Extend $lapis): void
    {
        $lapis->editorScript(__DIR__ . '/../editor/ai-translate.js');
    }
}
