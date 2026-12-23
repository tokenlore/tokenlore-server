<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Closure;
use Tokenlore\Db\Database;
use Tokenlore\Http\Middleware;
use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;
use Tokenlore\Stats\Costs;
use Tokenlore\Stats\Lists;
use Tokenlore\Stats\ParamError;
use Tokenlore\Stats\Sessions;
use Tokenlore\Stats\Stats;
use Tokenlore\Stats\Tech;

// Statistics routes (like stats_handlers.go): GET /api/stats, /api/models, /api/accounts,
// /api/stats/sessions, /api/stats/sessions/{id}, /api/stats/tech and /api/stats/costs.
// All with a session; the Go server's concurrency limit (limitStats) is dropped by design.
final class StatsHandlers
{
    private function __construct(private readonly Database $db, private readonly Closure $clock)
    {
    }

    /** @param (callable(): int)|null $clock Unix seconds (default: time()) */
    public static function register(Router $router, Middleware $mw, Database $db, ?callable $clock = null): void
    {
        $h = new self($db, $clock === null ? time(...) : Closure::fromCallable($clock));
        $sess = static fn(callable $handler): callable => Middleware::chain($handler, $mw->requireSession(), $mw->requireCsrf());
        $router->add('GET', '/api/stats', $sess($h->stats(...)));
        $router->add('GET', '/api/models', $sess($h->models(...)));
        $router->add('GET', '/api/accounts', $sess($h->accounts(...)));
        $router->add('GET', '/api/stats/sessions', $sess($h->sessions(...)));
        $router->add('GET', '/api/stats/sessions/{id}', $sess($h->session(...)));
        $router->add('GET', '/api/stats/tech', $sess($h->tech(...)));
        $router->add('GET', '/api/stats/costs', $sess($h->costs(...)));
    }

    /** 400 with the parameter name, without the input value. */
    public static function paramError(ParamError $e): Response
    {
        return ErrorCode::response(400, $e->errorCode, ['path' => $e->path]);
    }

    private function stats(Request $r): Response
    {
        try {
            return Response::json(200, (new Stats($this->db, $this->clock))->forUser((int) $r->attr('uid'), $r->query));
        } catch (ParamError $e) {
            return self::paramError($e);
        }
    }

    private function costs(Request $r): Response
    {
        try {
            return Response::json(200, (new Costs($this->db, $this->clock))->forUsers([(int) $r->attr('uid')], $r->query, legacyDays: true));
        } catch (ParamError $e) {
            return self::paramError($e);
        }
    }

    private function models(Request $r): Response
    {
        try {
            [$f] = Stats::parseQuery($r->query, ($this->clock)());
        } catch (ParamError $e) {
            return self::paramError($e);
        }
        return Response::json(200, (new Lists($this->db))->models((int) $r->attr('uid'), $f));
    }

    private function accounts(Request $r): Response
    {
        try {
            [$f] = Stats::parseQuery($r->query, ($this->clock)());
        } catch (ParamError $e) {
            return self::paramError($e);
        }
        return Response::json(200, (new Lists($this->db))->accounts((int) $r->attr('uid'), $f));
    }

    private function sessions(Request $r): Response
    {
        try {
            [$f] = Stats::parseQuery($r->query, ($this->clock)());
        } catch (ParamError $e) {
            return self::paramError($e);
        }
        return Response::json(200, (new Sessions($this->db))->list((int) $r->attr('uid'), $f));
    }

    /** @param array<string,string> $params */
    private function session(Request $r, array $params): Response
    {
        $res = (new Sessions($this->db))->beats((int) $r->attr('uid'), $params['id'] ?? '');
        return $res === null ? ErrorCode::response(404, 'session_not_found') : Response::json(200, $res);
    }

    private function tech(Request $r): Response
    {
        try {
            [$f] = Stats::parseQuery($r->query, ($this->clock)());
        } catch (ParamError $e) {
            return self::paramError($e);
        }
        return Response::json(200, (new Tech($this->db))->forUser((int) $r->attr('uid'), $f));
    }
}
