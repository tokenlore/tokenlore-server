<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Closure;
use Tokenlore\Audit;
use Tokenlore\Auth\AuthError;
use Tokenlore\Auth\Users;
use Tokenlore\Config\BaseUrl;
use Tokenlore\Config\ServerSettings;
use Tokenlore\Config\SettingError;
use Tokenlore\Db\Database;
use Tokenlore\Http\Middleware;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;
use Tokenlore\Stats\ParamError;
use Tokenlore\Stats\Stats;
use Tokenlore\Stats\Summaries;
use Tokenlore\Team\AdminRuleError;
use Tokenlore\Team\LinkError;
use Tokenlore\Team\Links;
use Tokenlore\Team\Members;

// Routen für Admins unter /api/admin/: Mitglieder verwalten (einladen, Links zum Zurücksetzen, Rolle übergeben, sperren),
// Team-Statistik und Server-Einstellungen. Ein Passwort für ein fremdes Konto legt der Admin nie fest, und Konten legt er
// nicht direkt an: dafür gibt es die Links (Team\Links, eingelöst über LinkHandlers).
// Alle laufen über requireSession, requireCsrf und requireAdmin. Die Rolle kommt aus der Sitzungsprüfung, die
// sie bei jeder Anfrage frisch aus der Tabelle users liest (Auth\Sessions::user): wem die Rechte entzogen
// werden, der verliert sie mit der nächsten Anfrage, ohne dass seine Sitzung enden muss.
final class AdminHandlers
{
    /** JSON-Rümpfe der Verwaltung. */
    private const MAX_BODY = 4096;
    /** PUT /api/admin/server: Zertifikat bis 64 KiB plus JSON-Hülle und maskierte Zeilenumbrüche. */
    private const MAX_SERVER_BODY = 64 * 1024 + 4096;
    /** Positive ID ohne führende Null, höchstens 16 Stellen (passt in int). */
    private const ID_PATTERN = '/^[1-9][0-9]{0,15}\z/';

    private readonly Closure $clock;
    private readonly Closure $extensionLoaded;
    private readonly Members $members;
    private readonly Links $links;

    /**
     * @param callable(): int $clock
     * @param callable(string): bool $extensionLoaded
     */
    private function __construct(
        private readonly Database $db,
        private readonly Users $users,
        private readonly ServerSettings $settings,
        callable $clock,
        private readonly Audit $audit,
        callable $extensionLoaded,
    ) {
        $this->clock = Closure::fromCallable($clock);
        $this->extensionLoaded = Closure::fromCallable($extensionLoaded);
        $this->members = new Members($db);
        $this->links = new Links($db, $this->clock);
    }

    /**
     * @param (callable(): int)|null $clock Unix-Sekunden (Standard: time()); dieselbe Uhr wie die Middleware
     * @param Audit|null $audit Sicherheitsprotokoll (Standard: error_log); jede gelungene Änderung, nur mit IDs
     * @param (callable(string): bool)|null $extensionLoaded Prüfung auf PHP-Erweiterungen (Standard: extension_loaded; Tests)
     */
    public static function register(
        Router $router,
        Middleware $mw,
        Database $db,
        Users $users,
        ServerSettings $settings,
        ?callable $clock = null,
        ?Audit $audit = null,
        ?callable $extensionLoaded = null,
    ): void {
        $h = new self($db, $users, $settings, $clock ?? time(...), $audit ?? new Audit(), $extensionLoaded ?? extension_loaded(...));
        $admin = static fn(callable $handler, callable ...$more): callable
            => Middleware::chain($handler, $mw->requireSession(), $mw->requireCsrf(), $mw->requireAdmin(), ...$more);
        $json = [$mw->jsonOnly(), $mw->maxBody(self::MAX_BODY)];
        // Aktionen ohne Rumpf: kein Content-Type nötig, ein Rumpf wird nicht gelesen.
        $empty = [$mw->maxBody(self::MAX_BODY)];

        $router->add('GET', '/api/admin/users', $admin($h->listUsers(...)));
        $router->add('POST', '/api/admin/users/{id}/transfer-admin', $admin($h->transferAdmin(...), ...$json));
        $router->add('POST', '/api/admin/users/{id}/reset-link', $admin($h->resetLink(...), ...$empty));
        $router->add('POST', '/api/admin/invites', $admin($h->invite(...), ...$json));
        $router->add('GET', '/api/admin/links', $admin($h->listLinks(...)));
        $router->add('POST', '/api/admin/links/{id}/renew', $admin($h->renewLink(...), ...$empty));
        $router->add('POST', '/api/admin/links/{id}/revoke', $admin($h->revokeLink(...), ...$empty));
        $router->add('POST', '/api/admin/users/{id}/disable', $admin($h->disable(...), ...$empty));
        $router->add('POST', '/api/admin/users/{id}/enable', $admin($h->enable(...), ...$empty));
        $router->add('GET', '/api/admin/server', $admin($h->getServer(...)));
        $router->add('PUT', '/api/admin/server', $admin($h->putServer(...), $mw->jsonOnly(), $mw->maxBody(self::MAX_SERVER_BODY)));
        $router->add('GET', '/api/admin/team/stats', $admin($h->teamStats(...)));
        $router->add('GET', '/api/admin/summaries', $admin($h->summaries(...)));
        $router->add('POST', '/api/admin/summaries/rebuild', $admin($h->rebuildSummaries(...), ...$empty));
    }

    /** Mitgliederliste; räumt dabei alte Links ab (ohne Cron, Team\Links). */
    private function listUsers(): Response
    {
        $this->links->purge();
        return Response::json(200, $this->members->list());
    }

    /**
     * Neue Einladung mit freiwilliger Notiz ({"note"}); 201 mit Token und Code, die nur diese Antwort enthält (die
     * Webseite baut daraus den Link #/link/<token>).
     */
    private function invite(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['note']);
        if ($req === null) {
            return self::badRequest();
        }
        try {
            $link = $this->links->invite((int) $r->attr('uid'), $req['note']);
        } catch (LinkError $e) {
            return self::linkError($e);
        }
        $this->audited($r, 'admin_eingeladen', null, ['link' => $link['id']]);
        return self::issued(201, $link);
    }

    /** Link zum Zurücksetzen für das Konto {id}; ersetzt einen früheren Link desselben Kontos. */
    private function resetLink(Request $r, array $p): Response
    {
        $id = self::id($p);
        if ($id === null) {
            return self::unknownUser();
        }
        try {
            $link = $this->links->reset((int) $r->attr('uid'), $id);
        } catch (AuthError $e) {
            return self::authError($e);
        } catch (LinkError $e) {
            return self::linkError($e);
        }
        $this->audited($r, 'admin_link_zuruecksetzen', $id, ['link' => $link['id']]);
        return self::issued(201, $link);
    }

    private function listLinks(): Response
    {
        return Response::json(200, $this->links->list());
    }

    /** „Neuen Link erzeugen“: 200 mit neuem Token und Code; der alte Link gilt nicht mehr. */
    private function renewLink(Request $r, array $p): Response
    {
        $id = self::id($p);
        if ($id === null) {
            return self::linkError(new LinkError(LinkError::UNKNOWN));
        }
        try {
            $link = $this->links->renew((int) $r->attr('uid'), $id);
        } catch (AuthError $e) {
            return self::authError($e);
        } catch (LinkError $e) {
            return self::linkError($e);
        }
        $this->audited($r, 'admin_link_neu', null, ['link' => $link['id']]);
        return self::issued(200, $link);
    }

    private function revokeLink(Request $r, array $p): Response
    {
        $id = self::id($p);
        if ($id === null) {
            return self::linkError(new LinkError(LinkError::UNKNOWN));
        }
        try {
            $this->links->revoke($id);
        } catch (LinkError $e) {
            return self::linkError($e);
        }
        $this->audited($r, 'admin_link_zurueckgezogen', null, ['link' => $id]);
        return Response::empty();
    }

    /** @param array{id:int,kind:string,token:string,code:string,expires_at:int} $link */
    private static function issued(int $status, array $link): Response
    {
        return Response::json($status, array_replace($link, ['expires_at' => Members::iso($link['expires_at'])]));
    }

    /**
     * Ereignis einer gelungenen Admin-Aktion: wer (Sitzung), von wo (IP), an welchem Konto; nie Namen, Notizen, Codes
     * oder Passwörter.
     *
     * @param array<string,int> $fields weitere IDs (link)
     */
    private function audited(Request $r, string $event, ?int $account, array $fields = []): void
    {
        $this->audit->request($r, $event, (int) $r->attr('uid'), $fields + ($account === null ? [] : ['konto' => $account]));
    }

    /**
     * Übergibt die Admin-Rolle des Aufrufers an das Konto {id}; der Rumpf nennt dessen Benutzernamen zur Bestätigung.
     * Danach ist der Aufrufer Mitglied (Team\Members::transfer).
     */
    private function transferAdmin(Request $r, array $p): Response
    {
        $id = self::id($p);
        if ($id === null) {
            return self::unknownUser();
        }
        $req = StrictJson::strings($r->body, ['username']);
        if ($req === null) {
            return self::badRequest();
        }
        try {
            $this->members->transfer((int) $r->attr('uid'), $id, $req['username']);
        } catch (AuthError $e) {
            return self::authError($e);
        } catch (AdminRuleError $e) {
            return self::ruleError($e);
        }
        $this->audited($r, 'admin_uebergeben', $id);
        return Response::empty();
    }

    private function disable(Request $r, array $p): Response
    {
        $id = self::id($p);
        if ($id === null) {
            return self::unknownUser();
        }
        try {
            $this->members->disable($id, ($this->clock)());
        } catch (AuthError $e) {
            return self::authError($e);
        } catch (AdminRuleError $e) {
            return self::ruleError($e);
        }
        $this->audited($r, 'admin_gesperrt', $id);
        return Response::empty();
    }

    private function enable(Request $r, array $p): Response
    {
        $id = self::id($p);
        if ($id === null) {
            return self::unknownUser();
        }
        try {
            $this->users->enable($id);
        } catch (AuthError $e) {
            return self::authError($e);
        }
        $this->audited($r, 'admin_entsperrt', $id);
        return Response::empty();
    }

    private function getServer(Request $r): Response
    {
        $fp = $this->settings->caFingerprint();
        return Response::json(200, [
            'public_url' => $this->settings->publicUrl(),
            'detected_url' => BaseUrl::detect($r, $this->settings->trustProxy()),
            'trust_proxy' => $this->settings->trustProxy(),
            'ca_fingerprint' => $fp === '' ? null : $fp,
            // Ohne Sodium prüft der Server keine Signaturen der Plugins; die Seite zeigt dann die Anleitung.
            'sodium' => ($this->extensionLoaded)('sodium'),
        ]);
    }

    /**
     * Ändert nur die genannten Felder, alles oder nichts. public_url und ca_pem: "" oder null entfernt den Wert.
     * Fehler: 400 mit path. Unbekannte Felder lehnt der Handler ab; Typen und Werte prüft ServerSettings::save,
     * seine Ausnahme nennt das betroffene Feld.
     */
    private function putServer(Request $r): Response
    {
        try {
            $data = json_decode($r->body, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::badRequest();
        }
        if (!$data instanceof \stdClass) {
            return self::badRequest();
        }
        $changes = get_object_vars($data);
        if (array_diff(array_keys($changes), ['public_url', 'trust_proxy', 'ca_pem']) !== []) {
            return self::badRequest();
        }
        try {
            $this->settings->save($changes);
        } catch (SettingError $e) {
            return self::invalid($e->getMessage(), $e->field);
        }
        // Ohne die Werte: Adresse und Zertifikat gehören nicht ins Protokoll.
        $this->audited($r, 'server_einstellungen', null);
        return Response::empty();
    }

    /**
     * Statistik eines Kontos (user=<id>) oder die Summe aller Konten (user=all), gleiche Form und Parameter
     * wie GET /api/stats.
     */
    private function teamStats(Request $r): Response
    {
        $user = $r->query['user'] ?? null;
        if ($user === 'all') {
            $uids = $this->members->ids();
        } elseif (is_string($user) && preg_match(self::ID_PATTERN, $user) === 1) {
            if (!$this->members->exists((int) $user)) {
                return self::unknownUser();
            }
            $uids = [(int) $user];
        } else {
            return self::invalid('user muss all oder eine Nutzer-ID sein', 'user');
        }
        $query = $r->query;
        unset($query['user']);
        try {
            $stats = new Stats($this->db, $this->clock);
            $res = $stats->forUsers($uids, $query);
            // Bei allen Mitgliedern zusätzlich die Aufteilung je Mitglied (Team-Diagramm).
            if ($user === 'all') {
                $res['by_user'] = $stats->byUser($uids, $query);
            }
            return Response::json(200, $res);
        } catch (ParamError $e) {
            return StatsHandlers::paramError($e);
        }
    }

    /** Stand der Summen der Auswertung: ready (fertig und nachgezogen), progress (0 bis 1). */
    private function summaries(Request $r): Response
    {
        return Response::json(200, (new Summaries($this->db))->status());
    }

    /**
     * „Summen neu berechnen“: verwirft die Summen; sie entstehen danach stückweise neu aus den Anfragen (bei jeder
     * Auswertung und jedem Liefern ein Stück). Bis dahin rechnet die Auswertung aus den Anfragen.
     */
    private function rebuildSummaries(Request $r): Response
    {
        (new Summaries($this->db))->reset();
        $this->audited($r, 'admin_summen_neu', null);
        return Response::empty();
    }

    /** @param array<string,string> $p */
    private static function id(array $p): ?int
    {
        $raw = $p['id'] ?? '';
        return preg_match(self::ID_PATTERN, $raw) === 1 ? (int) $raw : null;
    }

    private static function authError(AuthError $e): Response
    {
        return match ($e->reason) {
            AuthError::UNKNOWN_USER => self::unknownUser(),
            default => throw $e,
        };
    }

    private static function linkError(LinkError $e): Response
    {
        return match ($e->reason) {
            LinkError::UNKNOWN => Response::error(404, $e->getMessage()),
            LinkError::NOTE_INVALID => self::invalid($e->getMessage(), 'note'),
            LinkError::NOT_OPEN, LinkError::FOR_ADMIN, LinkError::FOR_DISABLED => Response::error(409, $e->getMessage()),
            default => throw $e,
        };
    }

    private static function ruleError(AdminRuleError $e): Response
    {
        return $e->reason === AdminRuleError::NAME_MISMATCH ? self::invalid($e->getMessage(), 'username') : Response::error(409, $e->getMessage());
    }

    private static function invalid(string $msg, string $path): Response
    {
        return Response::json(400, ['error' => $msg, 'path' => $path]);
    }

    private static function badRequest(): Response
    {
        return Response::error(400, 'Ungültige Anfrage');
    }

    private static function unknownUser(): Response
    {
        return Response::error(404, AuthError::of(AuthError::UNKNOWN_USER)->getMessage());
    }
}
