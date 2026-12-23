<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Tokenlore\Http\BasePath;
use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\PageText;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;

// Response for a database from the state before the plugin archive (Db\Migrator::isPreArchive): instead of errors every page shows
// the steps (back up, delete, set up anew, pair anew), the API answers 503 with MESSAGE. There is no migration;
// the database stays unchanged. Language: Http\PageText (?lang, cookie, Accept-Language). WebHandlers does not deliver the CSS here either, hence this class itself.
final class OldDatabaseHandlers
{
    /** Message of the API (503); the plugin shows it when pairing and delivering. */
    public const MESSAGE = ErrorCode::MESSAGES['old_database'];

    /** Feature of the API response by which the plugin tells this case apart from a busy server (503). */
    public const REASON = 'old_database';

    public static function register(Router $router): void
    {
        $router->apiFallback(static fn(): Response => ErrorCode::response(503, 'old_database', ['reason' => self::REASON]));
        $router->fallback(static function (Request $r): Response {
            if (($r->query['asset'] ?? null) === SetupHandlers::CSS_ASSET) {
                return SetupHandlers::stylesheet();
            }
            $html = self::render(['css' => BasePath::of($r) . '/index.php?asset=' . SetupHandlers::CSS_ASSET, 'lang' => PageText::lang($r)]);
            $response = (new Response(503, $html))
                ->withHeader('Content-Type', 'text/html; charset=utf-8')
                ->withHeader('Cache-Control', 'no-store');
            // The proxy setting is in the old database, which nobody reads here: Secure only with direct https.
            return PageText::finish($r, $response, $r->isHttps(false));
        });
    }

    /** @param array<string,mixed> $v */
    private static function render(array $v): string
    {
        return (static function (array $v): string {
            ob_start();
            try {
                require dirname(__DIR__, 2) . '/templates/old-database.php';
                return (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        })($v);
    }
}
