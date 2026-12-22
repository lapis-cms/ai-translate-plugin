<?php

declare(strict_types=1);

namespace Lapis\AiTranslate;

use InvalidArgumentException;
use Lapis\Auth\Auth;
use Lapis\Content\PageRepository;
use Lapis\Http\PassThroughExceptionRenderer;
use RuntimeException;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Status;
use Tempest\Router\Post;

use function is_numeric;
use function is_scalar;
use function Tempest\Intl\translate;
use function trim;

/**
 * Editor API endpoint for AI page translation into drafts.
 * Protected by Lapis editor session authentication and the X-Lapis-Token CSRF header.
 */
final readonly class AiTranslateController
{
    /** Authentication, page repository, and page translation service. */
    public function __construct(
        private Auth $auth,
        private PageRepository $pages,
        private PageTranslator $translator,
    ) {}

    /** Translates a page into a target locale draft. */
    #[Post('/_lapis/api/ai-translate/page')]
    public function translatePage(Request $request): Response
    {
        $denied = $this->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        /** @var mixed $rawId */
        $rawId = $request->body['page_id'] ?? $request->query['page_id'] ?? null;
        /** @var mixed $rawLocale */
        $rawLocale = $request->body['target_locale'] ?? $request->query['target_locale'] ?? null;
        $pageId = is_numeric($rawId) ? (int) $rawId : 0;
        $targetLocale = is_scalar($rawLocale) ? trim((string) $rawLocale) : '';

        if ($pageId <= 0 || '' === $targetLocale) {
            return self::error(translate('ai_translate.invalid_request'), Status::UNPROCESSABLE_CONTENT);
        }

        $page = $this->pages->find($pageId);

        if (null === $page) {
            return self::error(translate('lapis.http.page_not_found'), Status::NOT_FOUND);
        }

        try {
            $result = $this->translator->translate($page, $targetLocale, $this->auth->id());
        } catch (InvalidArgumentException|RuntimeException $exception) {
            return self::error($exception->getMessage(), Status::UNPROCESSABLE_CONTENT);
        }

        return new Json(['ok' => true, ...$result]);
    }

    /** Enforces Lapis editor session sign-in and CSRF token verification. */
    private function deny(Request $request): ?Response
    {
        $signedIn = $this->auth->check();

        if (! $signedIn) {
            return self::error(translate('lapis.http.please_sign_in'), Status::UNAUTHORIZED);
        }

        $tokenValid = $this->auth->verifyToken($request->headers->get('x-lapis-token'));

        if (! $tokenValid) {
            return self::error(translate('lapis.http.invalid_token_please_reload_page'), Status::FORBIDDEN);
        }

        return null;
    }

    /** Builds a JSON error response passed through Tempest's exception renderer unchanged. */
    private static function error(string $message, Status $status): Response
    {
        return PassThroughExceptionRenderer::mark(new Json(['ok' => false, 'error' => $message], $status));
    }
}
