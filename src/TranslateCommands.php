<?php

declare(strict_types=1);

namespace Lapis\AiTranslate;

use InvalidArgumentException;
use Lapis\Content\PageRepository;
use Lapis\LapisConfig;
use RuntimeException;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;

use function trim;

/** CLI commands for translating pages into drafts. */
final readonly class TranslateCommands
{
    /** Console output, site config, page repository, and page translator. */
    public function __construct(
        private Console $console,
        private LapisConfig $config,
        private PageRepository $pages,
        private PageTranslator $translator,
    ) {}

    /** Translates a page into a target locale draft via DeepL or an OpenAI-compatible LLM. */
    #[ConsoleCommand(
        name: 'translate:page',
        description: 'Translates a page into a draft in the target locale (./lapis translate:page <path> <target-locale> [--source=<locale>])',
    )]
    public function page(string $path, string $targetLocale, ?string $source = null): ExitCode
    {
        $sourceLocale = null === $source || '' === trim($source) ? $this->config->locale : trim($source);

        if (! $this->config->hasLocale($sourceLocale)) {
            $this->console->error("Unknown source locale '{$sourceLocale}'.");

            return ExitCode::INVALID;
        }

        $normalized = PageRepository::normalizePath($path);
        $page = $this->pages->findByPath($normalized, $sourceLocale);

        if (null === $page) {
            $this->console->error("Page not found: /{$normalized} ({$sourceLocale}).");

            return ExitCode::ERROR;
        }

        try {
            $result = $this->translator->translate($page, trim($targetLocale));
        } catch (InvalidArgumentException $exception) {
            $this->console->error($exception->getMessage());

            return ExitCode::INVALID;
        } catch (RuntimeException $exception) {
            $this->console->error($exception->getMessage());

            return ExitCode::ERROR;
        }

        $this->console->success("Translated {$result['blocks_translated']} block(s) into {$result['locale']} draft via {$result['provider']}: {$result['url']}");

        return ExitCode::SUCCESS;
    }
}
