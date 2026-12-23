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

// Team page for reading under /api/team/: for the admin and for members with the switch "Team-Übersicht" on
// (Middleware::requireTeamView, fresh per request). Returns only what the team page shows (Team\Overview::forMembers), the
// costs (Overview::costs) and the names for it; nothing can be managed here, that stays under /api/admin/ (AdminHandlers).
final class TeamHandlers
{
    private function __construct(private readonly Database $db, private readonly Closure $clock)
    {
    }

    /** @param (callable(): int)|null $clock Unix seconds (default: time()) */
    public static function register(Router $router, Middleware $mw, Database $db, ?callable $clock = null): void
    {
        $h = new self($db, $clock === null ? time(...) : Closure::fromCallable($clock));
        $team = static fn(callable $handler): callable
            => Middleware::chain($handler, $mw->requireSession(), $mw->requireCsrf(), $mw->requireTeamView());
        $router->add('GET', '/api/team/stats', $team($h->stats(...)));
        $router->add('GET', '/api/team/costs', $team($h->costs(...)));
        $router->add('GET', '/api/team/users', $team($h->users(...)));
    }

    /**
     * Like GET /api/admin/team/stats, but only with user, range, from, to and tz (otherwise 400 unknown_param with the name)
     * and only with the keys of the team page. 404 for an unknown account.
     */
    private function stats(Request $r): Response
    {
        return $this->answer(function () use ($r): array {
            Overview::checkMemberQuery($r->query);
            return Overview::forMembers((new Overview($this->db, $this->clock))->stats($r->query));
        });
    }

    /** Costs of a time range: parameters, 400 and 404 like stats(). */
    private function costs(Request $r): Response
    {
        return $this->answer(function () use ($r): array {
            Overview::checkMemberQuery($r->query);
            return (new Overview($this->db, $this->clock))->costs($r->query);
        });
    }

    /** @param Closure(): array<string,mixed> $data */
    private function answer(Closure $data): Response
    {
        try {
            return Response::json(200, $data());
        } catch (ParamError $e) {
            return StatsHandlers::paramError($e);
        } catch (AuthError $e) {
            return $e->reason === AuthError::UNKNOWN_USER ? $e->response(404) : throw $e;
        }
    }

    /** Names for the selection per member: all accounts, only id and username (Team\Members::names). */
    private function users(): Response
    {
        return Response::json(200, (new Members($this->db))->names());
    }
}
