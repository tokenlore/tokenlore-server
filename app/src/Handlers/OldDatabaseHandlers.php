<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\PageText;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;

// Antwort bei einer Datenbank vom Stand vor dem Plugin-Archiv (Db\Migrator::isPreArchive): Statt Fehlern zeigt jede Seite
// die Schritte (sichern, löschen, neu einrichten, neu koppeln), die API antwortet 503 mit MESSAGE. Eine Umstellung gibt
// es nicht; die Datenbank bleibt unverändert. Sprache: Http\PageText (?lang, Cookie, Accept-Language). Das CSS liefert WebHandlers auch hier nicht, deshalb diese Klasse selbst.
final class OldDatabaseHandlers
{
    /** Meldung der API (503); das Plugin zeigt sie bei Koppeln und Liefern. */
    public const MESSAGE = ErrorCode::MESSAGES['old_database'];

    /** Merkmal der API-Antwort, an dem das Plugin diesen Fall von einem ausgelasteten Server (503) unterscheidet. */
    public const REASON = 'old_database';

    public static function register(Router $router): void
    {
        $router->apiFallback(static fn(): Response => ErrorCode::response(503, 'old_database', ['reason' => self::REASON]));
        $router->fallback(static function (Request $r): Response {
            if (($r->query['asset'] ?? null) === SetupHandlers::CSS_ASSET) {
                return SetupHandlers::stylesheet();
            }
            $html = self::render(['css' => $r->scriptBase . '/index.php?asset=' . SetupHandlers::CSS_ASSET, 'lang' => PageText::lang($r)]);
            $response = (new Response(503, $html))
                ->withHeader('Content-Type', 'text/html; charset=utf-8')
                ->withHeader('Cache-Control', 'no-store');
            // Die Proxy-Einstellung steht in der alten Datenbank, die hier niemand liest: Secure nur bei direktem https.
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
