<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Closure;
use Tokenlore\Auth\AuthError;
use Tokenlore\Db\Database;
use Tokenlore\Http\Middleware;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;
use Tokenlore\Stats\ParamError;
use Tokenlore\Team\Members;
use Tokenlore\Team\Overview;

// Team-Seite zum Lesen unter /api/team/: für den Admin und Mitglieder mit Schalter „Team-Übersicht“ an
// (Middleware::requireTeamView, je Anfrage frisch). Liefert nur, was die Team-Seite zeigt (Team\Overview::forMembers) und
// die Namen dazu; verwalten lässt sich hier nichts, das bleibt unter /api/admin/ (AdminHandlers).
final class TeamHandlers
{
    private function __construct(private readonly Database $db, private readonly Closure $clock)
    {
    }

    /** @param (callable(): int)|null $clock Unix-Sekunden (Standard: time()) */
    public static function register(Router $router, Middleware $mw, Database $db, ?callable $clock = null): void
    {
        $h = new self($db, $clock === null ? time(...) : Closure::fromCallable($clock));
        $team = static fn(callable $handler): callable
            => Middleware::chain($handler, $mw->requireSession(), $mw->requireCsrf(), $mw->requireTeamView());
        $router->add('GET', '/api/team/stats', $team($h->stats(...)));
        $router->add('GET', '/api/team/users', $team($h->users(...)));
    }

    /**
     * Wie GET /api/admin/team/stats, aber nur mit user, range, from, to und tz (sonst 400 unknown_param mit dem Namen)
     * und nur mit den Schlüsseln der Team-Seite. 404 bei unbekanntem Konto.
     */
    private function stats(Request $r): Response
    {
        try {
            Overview::checkMemberQuery($r->query);
            return Response::json(200, Overview::forMembers((new Overview($this->db, $this->clock))->stats($r->query)));
        } catch (ParamError $e) {
            return StatsHandlers::paramError($e);
        } catch (AuthError $e) {
            return $e->reason === AuthError::UNKNOWN_USER ? $e->response(404) : throw $e;
        }
    }

    /** Namen für die Auswahl je Mitglied: alle Konten, nur id und username (Team\Members::names). */
    private function users(): Response
    {
        return Response::json(200, (new Members($this->db))->names());
    }
}
