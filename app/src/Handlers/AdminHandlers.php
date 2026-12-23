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
use Tokenlore\Email\Duty;
use Tokenlore\Http\Middleware;
use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\PageText;
use Tokenlore\Http\Router;
use Tokenlore\Mail\MailConfigError;
use Tokenlore\Mail\MailError;
use Tokenlore\Mail\Mailer;
use Tokenlore\Mail\MailFile;
use Tokenlore\Mail\MailText;
use Tokenlore\Stats\ParamError;
use Tokenlore\Stats\Summaries;
use Tokenlore\Email\AddressError;
use Tokenlore\Team\AdminRuleError;
use Tokenlore\Team\Invitations;
use Tokenlore\Team\LinkError;
use Tokenlore\Team\Links;
use Tokenlore\Team\Members;
use Tokenlore\Team\Overview;
use Tokenlore\Team\TeamView;
use Tokenlore\Team\TeamViewError;

// Routen für Admins unter /api/admin/: Mitglieder verwalten (per Mail einladen, Rolle übergeben, sperren, Schalter
// „Team-Übersicht“ einzeln und für alle), Team-Statistik,
// Server-Einstellungen und Mailversand (Stand, „Erneut prüfen“, Testmail, Vorlage der Datei; die Angaben selbst stehen nur in
// mail.local.php). Ein Passwort für ein fremdes Konto legt der Admin nie fest, und Konten legt er nicht direkt an: dafür
// gibt es die Einladungen per Mail (Team\Invitations, eingelöst über LinkHandlers). Ein vergessenes Passwort setzt jedes
// Konto selbst zurück („Passwort vergessen?“, PasswordHandlers).
// Alle laufen über requireSession, requireCsrf und requireAdmin. Die Rolle kommt aus der Sitzungsprüfung, die
// sie bei jeder Anfrage frisch aus der Tabelle users liest (Auth\Sessions::user): wem die Rechte entzogen
// werden, der verliert sie mit der nächsten Anfrage, ohne dass seine Sitzung enden muss.
final class AdminHandlers
{
    /** JSON-Rümpfe der Verwaltung. */
    private const MAX_BODY = 4096;
    /** PUT /api/admin/server: Zertifikat bis 64 KiB plus JSON-Hülle und maskierte Zeilenumbrüche. */
    private const MAX_SERVER_BODY = 64 * 1024 + 4096;
    private const ID_PATTERN = Overview::ID_PATTERN;

    private readonly Closure $clock;
    private readonly Closure $extensionLoaded;
    private readonly Closure $addressOf;
    private readonly Members $members;
    private readonly TeamView $teamView;
    private readonly Links $links;
    private readonly Invitations $invitations;

    /**
     * @param callable(): int $clock
     * @param callable(string): bool $extensionLoaded
     * @param callable(int): ?string $addressOf
     */
    private function __construct(
        private readonly Database $db,
        private readonly Users $users,
        private readonly ServerSettings $settings,
        private readonly Mailer $mailer,
        callable $clock,
        private readonly Audit $audit,
        callable $extensionLoaded,
        callable $addressOf,
    ) {
        $this->clock = Closure::fromCallable($clock);
        $this->extensionLoaded = Closure::fromCallable($extensionLoaded);
        $this->addressOf = Closure::fromCallable($addressOf);
        $this->members = new Members($db);
        $this->teamView = new TeamView($db);
        $this->links = new Links($db, $this->clock);
        $this->invitations = new Invitations($this->links, $mailer);
    }

    /**
     * @param (callable(): int)|null $clock Unix-Sekunden (Standard: time()); dieselbe Uhr wie die Middleware
     * @param Audit|null $audit Sicherheitsprotokoll (Standard: error_log); jede gelungene Änderung, nur mit IDs
     * @param (callable(string): bool)|null $extensionLoaded Prüfung auf PHP-Erweiterungen (Standard: extension_loaded; Tests)
     * @param (callable(int): ?string)|null $addressOf bestätigte Adresse eines Kontos für die Testmail (Email\Addresses::confirmed);
     *        null: keine. Ohne Angabe hat kein Konto eine (Tests).
     */
    public static function register(
        Router $router,
        Middleware $mw,
        Database $db,
        Users $users,
        ServerSettings $settings,
        Mailer $mailer,
        ?callable $clock = null,
        ?Audit $audit = null,
        ?callable $extensionLoaded = null,
        ?callable $addressOf = null,
    ): void {
        $h = new self($db, $users, $settings, $mailer, $clock ?? time(...), $audit ?? new Audit(), $extensionLoaded ?? extension_loaded(...),
            $addressOf ?? static fn(int $uid): ?string => null);
        $admin = static fn(callable $handler, callable ...$more): callable
            => Middleware::chain($handler, $mw->requireSession(), $mw->requireCsrf(), $mw->requireAdmin(), ...$more);
        // Für die Seite „Mailversand einrichten“: Stand und „Erneut prüfen“ gehen auch, solange der Versand fehlt.
        $mailSetup = static fn(callable $handler, callable ...$more): callable
            => Middleware::chain($handler, $mw->requireSession(Duty::MAIL), $mw->requireCsrf(), $mw->requireAdmin(), ...$more);
        $json = [$mw->jsonOnly(), $mw->maxBody(self::MAX_BODY)];
        // Aktionen ohne Rumpf: kein Content-Type nötig, ein Rumpf wird nicht gelesen.
        $empty = [$mw->maxBody(self::MAX_BODY)];

        $router->add('GET', '/api/admin/users', $admin($h->listUsers(...)));
        $router->add('POST', '/api/admin/users/{id}/transfer-admin', $admin($h->transferAdmin(...), ...$json));
        $router->add('POST', '/api/admin/invites', $admin($h->invite(...), ...$json));
        $router->add('GET', '/api/admin/links', $admin($h->listLinks(...)));
        $router->add('POST', '/api/admin/links/{id}/renew', $admin($h->resendInvite(...), ...$empty));
        $router->add('POST', '/api/admin/links/{id}/revoke', $admin($h->revokeLink(...), ...$empty));
        $router->add('POST', '/api/admin/links/{id}/remove', $admin($h->removeLink(...), ...$empty));
        $router->add('POST', '/api/admin/users/{id}/disable', $admin($h->disable(...), ...$empty));
        $router->add('POST', '/api/admin/users/{id}/enable', $admin($h->enable(...), ...$empty));
        $router->add('PUT', '/api/admin/users/{id}/team-view', $admin($h->setTeamView(...), ...$json));
        $router->add('PUT', '/api/admin/team-view', $admin($h->setTeamViewAll(...), ...$json));
        $router->add('GET', '/api/admin/server', $mailSetup($h->getServer(...)));
        $router->add('PUT', '/api/admin/server', $admin($h->putServer(...), $mw->jsonOnly(), $mw->maxBody(self::MAX_SERVER_BODY)));
        $router->add('POST', '/api/admin/mail/check', $mailSetup($h->checkMail(...), ...$empty));
        $router->add('POST', '/api/admin/mail/test', $admin($h->testMail(...), ...$json));
        $router->add('GET', '/api/admin/mail/template', $mailSetup($h->mailTemplate(...)));
        $router->add('GET', '/api/admin/team/stats', $admin($h->teamStats(...)));
        $router->add('GET', '/api/admin/summaries', $admin($h->summaries(...)));
        $router->add('POST', '/api/admin/summaries/rebuild', $admin($h->rebuildSummaries(...), ...$empty));
    }

    /** Mitgliederliste; räumt dabei alte Einladungen ab (ohne Cron, Team\Links). */
    private function listUsers(): Response
    {
        $this->links->purge();
        return Response::json(200, $this->members->list());
    }

    /**
     * „Einladen“ ({"email", "lang"}; lang leer: nach der Anfrage): schickt den Link an die Adresse. 201 mit id, email,
     * lang, expires_at (ohne Token: das steht nur in der Mail). 400 email_invalid; 409 email_taken (Adresse hängt an
     * einem Konto), invite_open mit id (offene Einladung: „Erneut senden“), mail_not_configured; 502 mail_failed (dann
     * gibt es keine Einladung).
     */
    private function invite(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['email', 'lang']);
        $lang = $req === null ? null : self::mailLang($r, $req['lang']);
        if ($req === null || $lang === null) {
            return self::badRequest();
        }
        try {
            $link = $this->invitations->invite((int) $r->attr('uid'), $req['email'], $lang, $this->server($r));
        } catch (AddressError $e) {
            return $e->response($e->reason === AddressError::TAKEN ? 409 : 400, ['path' => 'email']);
        } catch (LinkError $e) {
            return self::linkError($e);
        } catch (MailConfigError $e) {
            return self::mailConfigError($e);
        } catch (MailError $e) {
            $this->audited($r, 'admin_invite_failed', null, ['kind' => $e->kind]);
            return self::mailError($e);
        }
        $this->audited($r, 'admin_invited', null, ['link' => $link['id']]);
        return self::invitation(201, $link);
    }

    private function listLinks(): Response
    {
        return Response::json(200, $this->links->list());
    }

    /**
     * „Erneut senden“: neuer Link an die Adresse der Einladung, in der Sprache vom Einladen; der alte gilt nicht mehr.
     * 200 wie beim Einladen; 404 link_not_found; 409 email_taken (die Einladung gilt dann nicht mehr),
     * mail_not_configured; 502 mail_failed.
     */
    private function resendInvite(Request $r, array $p): Response
    {
        $id = self::id($p);
        if ($id === null) {
            return self::linkError(new LinkError(LinkError::UNKNOWN));
        }
        try {
            $link = $this->invitations->resend((int) $r->attr('uid'), $id, $this->server($r));
        } catch (AddressError $e) {
            return $e->response(409, ['path' => 'email']);
        } catch (LinkError $e) {
            return self::linkError($e);
        } catch (MailConfigError $e) {
            return self::mailConfigError($e);
        } catch (MailError $e) {
            $this->audited($r, 'admin_invite_failed', null, ['kind' => $e->kind, 'link' => $id]);
            return self::mailError($e);
        }
        $this->audited($r, 'admin_link_renewed', null, ['link' => $link['id']]);
        return self::invitation(200, $link);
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
        $this->audited($r, 'admin_link_revoked', null, ['link' => $id]);
        return Response::empty();
    }

    /**
     * „Entfernen“ für eine beendete Einladung: 204, auch wenn es sie schon nicht mehr gibt (dann ohne Eintrag im
     * Protokoll); 409 link_still_open, wenn sie gilt.
     */
    private function removeLink(Request $r, array $p): Response
    {
        $id = self::id($p);
        if ($id === null) {
            return self::linkError(new LinkError(LinkError::UNKNOWN));
        }
        try {
            $removed = $this->links->remove($id);
        } catch (LinkError $e) {
            return self::linkError($e);
        }
        if ($removed) {
            $this->audited($r, 'admin_link_removed', null, ['link' => $id]);
        }
        return Response::empty();
    }

    /** @param array{id:int,email:string,lang:string,expires_at:int} $link */
    private static function invitation(int $status, array $link): Response
    {
        return Response::json($status, array_replace($link, ['expires_at' => Members::iso($link['expires_at'])]));
    }

    /** Sprache aus dem Rumpf; leer: nach der Anfrage (PageText::lang); unbekannt: null (400). */
    private static function mailLang(Request $r, string $field): ?string
    {
        if ($field === '') {
            return PageText::lang($r);
        }
        return in_array($field, MailText::LANGS, true) ? $field : null;
    }

    private function server(Request $r): string
    {
        return BaseUrl::effective($r, $this->settings->publicUrl(), $this->settings->trustProxy());
    }

    /**
     * Ereignis einer Admin-Aktion: wer (Sitzung), von wo (IP), an welchem Konto; nie Namen, Adressen, Codes oder
     * Passwörter.
     *
     * @param array<string,int|string> $fields weitere IDs (link) oder die Art eines Mailfehlers (kind)
     */
    private function audited(Request $r, string $event, ?int $account, array $fields = []): void
    {
        $this->audit->request($r, $event, (int) $r->attr('uid'), $fields + ($account === null ? [] : ['account' => $account]));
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
        $this->audited($r, 'admin_transferred', $id);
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
        $this->audited($r, 'admin_blocked', $id);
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
        $this->audited($r, 'admin_unblocked', $id);
        return Response::empty();
    }

    /**
     * Schalter „Team-Übersicht“ eines Mitglieds ({"on": true|false}); wirkt mit dessen nächster Anfrage. 204; 400
     * bad_request; 404 unknown_user; 409 team_view_admin (der Admin sieht sie immer), team_view_disabled (gesperrt).
     */
    private function setTeamView(Request $r, array $p): Response
    {
        $id = self::id($p);
        if ($id === null) {
            return self::unknownUser();
        }
        $on = self::switchValue($r);
        if ($on === null) {
            return self::badRequest();
        }
        try {
            $this->teamView->set($id, $on);
        } catch (AuthError $e) {
            return self::authError($e);
        } catch (TeamViewError $e) {
            return $e->response(409);
        }
        $this->audited($r, $on ? 'admin_team_view_on' : 'admin_team_view_off', $id);
        return Response::empty();
    }

    /** „Alle an“ und „Alle aus“ ({"on": true|false}): alle nicht gesperrten Mitglieder (Team\TeamView::setAll). 204; 400. */
    private function setTeamViewAll(Request $r): Response
    {
        $on = self::switchValue($r);
        if ($on === null) {
            return self::badRequest();
        }
        $this->teamView->setAll($on);
        $this->audited($r, $on ? 'admin_team_view_all_on' : 'admin_team_view_all_off', null);
        return Response::empty();
    }

    /** Rumpf {"on": true|false}, sonst null (400): das Feld muss da sein, andere Felder gibt es nicht. */
    private static function switchValue(Request $r): ?bool
    {
        [$v] = StrictJson::decode($r->body, ['on' => 'bool']);
        return $v === null ? null : ($v['on'] ?? null);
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
            // Stand des Mailversands ohne Benutzer und Passwort (Mail\Mailer::status).
            'mail' => $this->mailer->status(),
        ]);
    }

    /**
     * „Erneut prüfen“: meldet sich mit den Angaben aus mail.local.php beim Mailserver an, ohne etwas zu verschicken.
     * Gelingt das, gilt der Versand mit genau diesen Angaben als eingerichtet. 200 mit dem neuen Stand; 409, wenn die
     * Datei fehlt oder einen Fehler hat; 502, wenn der Mailserver ablehnt.
     */
    private function checkMail(Request $r): Response
    {
        try {
            $this->mailer->verify();
        } catch (MailConfigError $e) {
            return self::mailConfigError($e);
        } catch (MailError $e) {
            $this->audited($r, 'mail_check_failed', null, ['kind' => $e->kind]);
            return self::mailError($e);
        }
        $this->audited($r, 'mail_checked', null);
        return Response::json(200, $this->mailer->status());
    }

    /**
     * „Testmail senden“ an die eigene Adresse des Admins, in der Sprache der Seite ({"lang": "de"|"en"}, sonst nach der
     * Anfrage). 204; 409 ohne eigene Adresse oder ohne gültige Datei; 502, wenn der Versand scheitert (der Fehler steht
     * danach im Stand, bis wieder eine Mail rausgeht).
     */
    private function testMail(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['lang']);
        if ($req === null || !in_array($req['lang'], ['', ...MailText::LANGS], true)) {
            return self::badRequest();
        }
        $lang = $req['lang'] !== '' ? $req['lang'] : PageText::lang($r);
        $to = ($this->addressOf)((int) $r->attr('uid'));
        if ($to === null) {
            return ErrorCode::response(409, 'mail_no_address');
        }
        $server = $this->server($r);
        try {
            $this->mailer->send($to, MailText::get($lang, 'test.subject'), MailText::get($lang, 'test.body', ['server' => $server]));
        } catch (MailConfigError $e) {
            return self::mailConfigError($e);
        } catch (MailError $e) {
            $this->audited($r, 'mail_test_failed', null, ['kind' => $e->kind]);
            return self::mailError($e);
        }
        $this->audited($r, 'mail_test_sent', null);
        return Response::empty();
    }

    /**
     * Vorlage der Datei mail.local.php für die Seite „Mailversand einrichten“ (?lang=de|en, sonst nach der Anfrage), aus
     * derselben Quelle wie die Einrichtungsseite (MailFile::template). 200 {"file", "template"}; 400 bei unbekannter Sprache.
     */
    private function mailTemplate(Request $r): Response
    {
        $raw = $r->query['lang'] ?? '';
        if (!is_string($raw) || !in_array($raw, ['', ...MailText::LANGS], true)) {
            return self::badRequest();
        }
        $lang = $raw !== '' ? $raw : PageText::lang($r);
        return Response::json(200, ['file' => MailFile::NAME, 'template' => MailFile::template($lang)]);
    }

    private static function mailConfigError(MailConfigError $e): Response
    {
        return ErrorCode::response(409, 'mail_not_configured', $e->toArray());
    }

    private static function mailError(MailError $e): Response
    {
        return ErrorCode::response(502, 'mail_failed', ['kind' => $e->kind, 'detail' => $e->detail]);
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
            return ErrorCode::response(400, $e->errorCode, ['path' => $e->field]);
        }
        // Ohne die Werte: Adresse und Zertifikat gehören nicht ins Protokoll.
        $this->audited($r, 'server_settings_changed', null);
        return Response::empty();
    }

    /**
     * Statistik eines Kontos (user=<id>) oder die Summe aller Konten (user=all), gleiche Form und Parameter
     * wie GET /api/stats, bei user=all mit by_user (Team\Overview). Mitglieder mit Team-Übersicht lesen über
     * GET /api/team/stats nur einen Teil davon (TeamHandlers).
     */
    private function teamStats(Request $r): Response
    {
        try {
            return Response::json(200, (new Overview($this->db, $this->clock))->stats($r->query));
        } catch (ParamError $e) {
            return StatsHandlers::paramError($e);
        } catch (AuthError $e) {
            return self::authError($e);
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
        $this->audited($r, 'admin_totals_recalculated', null);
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
            LinkError::UNKNOWN => $e->response(404),
            LinkError::NOT_OPEN, LinkError::STILL_OPEN, LinkError::INVITE_OPEN => $e->response(409),
            default => throw $e,
        };
    }

    private static function ruleError(AdminRuleError $e): Response
    {
        return $e->reason === AdminRuleError::NAME_MISMATCH ? $e->response(400, ['path' => 'username']) : $e->response(409);
    }

    private static function badRequest(): Response
    {
        return ErrorCode::response(400, 'bad_request');
    }

    private static function unknownUser(): Response
    {
        return AuthError::of(AuthError::UNKNOWN_USER)->response(404);
    }
}
