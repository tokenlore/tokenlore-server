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

// Routes for admins under /api/admin/: manage members (invite by mail, transfer role, block, switch
// "Team-Übersicht" individually and for all), team statistics,
// server settings and mail sending (state, "Erneut prüfen", test mail, template of the file; the details themselves are only in
// mail.local.php). The admin never sets a password for someone else's account, and does not create accounts directly: for that
// there are the invitations by mail (Team\Invitations, redeemed via LinkHandlers). A forgotten password is reset by every
// account itself ("Passwort vergessen?", PasswordHandlers).
// All run through requireSession, requireCsrf and requireAdmin. The role comes from the session check, which
// reads it freshly from the table users on every request (Auth\Sessions::user): whoever has the rights taken away
// loses them with the next request, without their session having to end.
final class AdminHandlers
{
    /** JSON bodies of the administration. */
    private const MAX_BODY = 4096;
    /** PUT /api/admin/server: certificate up to 64 KiB plus JSON wrapper and escaped line breaks. */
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
     * @param (callable(): int)|null $clock Unix seconds (default: time()); same clock as the middleware
     * @param Audit|null $audit security log (default: error_log); every successful change, only with IDs
     * @param (callable(string): bool)|null $extensionLoaded check for PHP extensions (default: extension_loaded; tests)
     * @param (callable(int): ?string)|null $addressOf confirmed address of an account for the test mail (Email\Addresses::confirmed);
     *        null: none. If not given, no account has one (tests).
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
        // For the "Mailversand einrichten" page: state and "Erneut prüfen" also work as long as sending is missing.
        $mailSetup = static fn(callable $handler, callable ...$more): callable
            => Middleware::chain($handler, $mw->requireSession(Duty::MAIL), $mw->requireCsrf(), $mw->requireAdmin(), ...$more);
        $json = [$mw->jsonOnly(), $mw->maxBody(self::MAX_BODY)];
        // Actions without a body: no Content-Type needed, a body is not read.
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

    /** Member list; cleans up old invitations along the way (without cron, Team\Links). */
    private function listUsers(): Response
    {
        $this->links->purge();
        return Response::json(200, $this->members->list());
    }

    /**
     * "Einladen" ({"email", "lang"}; lang empty: from the request): sends the link to the address. 201 with id, email,
     * lang, expires_at (without token: that is only in the mail). 400 email_invalid; 409 email_taken (address is
     * attached to an account), invite_open with id (open invitation: "Erneut senden"), mail_not_configured; 502 mail_failed (then
     * there is no invitation).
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
     * "Erneut senden": new link to the address of the invitation, in the language chosen when inviting; the old one is no longer valid.
     * 200 as when inviting; 404 link_not_found; 409 email_taken (the invitation is then no longer valid),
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
     * "Entfernen" for an ended invitation: 204, even if it no longer exists (then without an entry in the
     * log); 409 link_still_open if it is valid.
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

    /** Language from the body; empty: from the request (PageText::lang); unknown: null (400). */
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
     * Event of an admin action: who (session), from where (IP), at which account; never names, addresses, codes or
     * passwords.
     *
     * @param array<string,int|string> $fields further IDs (link) or the kind of a mail error (kind)
     */
    private function audited(Request $r, string $event, ?int $account, array $fields = []): void
    {
        $this->audit->request($r, $event, (int) $r->attr('uid'), $fields + ($account === null ? [] : ['account' => $account]));
    }

    /**
     * Transfers the admin role of the caller to the account {id}; the body names its username for confirmation.
     * Afterwards the caller is a member (Team\Members::transfer).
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
     * Switch "Team-Übersicht" of a member ({"on": true|false}); takes effect with their next request. 204; 400
     * bad_request; 404 unknown_user; 409 team_view_admin (the admin always sees it), team_view_disabled (blocked).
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

    /** "Alle an" and "Alle aus" ({"on": true|false}): all not blocked members (Team\TeamView::setAll). 204; 400. */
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

    /** Body {"on": true|false}, otherwise null (400): the field must be there, there are no other fields. */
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
            // Without Sodium the server checks no signatures of the plugins; the page then shows the instructions.
            'sodium' => ($this->extensionLoaded)('sodium'),
            // State of mail sending without user and password (Mail\Mailer::status).
            'mail' => $this->mailer->status(),
        ]);
    }

    /**
     * "Erneut prüfen": signs in with the details from mail.local.php at the mail server, without sending anything.
     * If that succeeds, sending with exactly these details counts as set up. 200 with the new state; 409 if the
     * file is missing or has an error; 502 if the mail server refuses.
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
     * "Testmail senden" to the admin's own address, in the language of the page ({"lang": "de"|"en"}, otherwise from the
     * request). 204; 409 if the admin has no confirmed address or without a valid file; 502 if sending fails (the error then
     * appears in the state, until another mail goes out).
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
     * Template of the file mail.local.php for the "Mailversand einrichten" page (?lang=de|en, otherwise from the request), from
     * the same source as the setup page (MailFile::template). 200 {"file", "template"}; 400 for an unknown language.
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
     * Changes only the fields mentioned, all or nothing. public_url and ca_pem: "" or null removes the value.
     * Errors: 400 with path. The handler rejects unknown fields; types and values are checked by ServerSettings::save,
     * its exception names the affected field.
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
        // Without the values: address and certificate do not belong in the log.
        $this->audited($r, 'server_settings_changed', null);
        return Response::empty();
    }

    /**
     * Statistics of an account (user=<id>) or the sum of all accounts (user=all), same form and parameters
     * as GET /api/stats, with by_user for user=all (Team\Overview). Members with team overview read via
     * GET /api/team/stats only part of it (TeamHandlers).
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

    /** State of the totals for the analysis: ready (finished and caught up), progress (0 to 1). */
    private function summaries(Request $r): Response
    {
        return Response::json(200, (new Summaries($this->db))->status());
    }

    /**
     * "Summen neu berechnen": discards the totals; they are then recreated step by step from the requests (a piece at
     * every analysis and every delivery). Until then the analysis computes from the requests.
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
