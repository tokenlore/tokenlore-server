<?php

declare(strict_types=1);

namespace Tokenlore\Auth;

use Closure;
use PDO;
use PDOException;
use Tokenlore\Db\Database;
use Tokenlore\Http\SessionResolver;

// Web-Sitzungen wie internal/auth/sessions.go: Anmeldung mit Sperre nach Fehlversuchen, Passwortwechsel, eigener
// Benutzername,
// Abmelden und Widerruf, dazu die Liste der eigenen Anmeldungen. In der Datenbank steht nur sha256(token) als BLOB;
// nach außen trägt eine Sitzung die zufällige public_id. Gesperrte Konten (disabled_at)
// melden sich nicht an, ihre Sitzungen gelten nicht. Zeiten sind Unix-Sekunden.
final class Sessions implements SessionResolver
{
    /** Absolute Gültigkeit einer Web-Sitzung: 14 Tage. */
    public const TTL = 14 * 24 * 3600;
    /** So viele Fehlversuche sperren das Konto für LOCK_DURATION. */
    public const MAX_FAILED_LOGINS = 10;
    public const LOCK_DURATION = 15 * 60;
    /** „Zuletzt aktiv“ wird höchstens so oft geschrieben (Sekunden), nicht bei jeder Anfrage. */
    public const SEEN_INTERVAL = 5 * 60;
    /** Ergebnisse von revokeOne. */
    public const REVOKED = 'revoked';
    public const CURRENT = 'current';
    public const UNKNOWN = 'unknown';

    private readonly ?Closure $afterLockCheck;

    /**
     * @param (callable(): void)|null $afterLockCheck Test-Haken zwischen Sperrprüfung und Abschluss
     */
    public function __construct(private readonly Database $db, ?callable $afterLockCheck = null)
    {
        $this->afterLockCheck = $afterLockCheck === null ? null : Closure::fromCallable($afterLockCheck);
    }

    /** sha256(token) als Rohbytes; nur dieser Wert steht in web_sessions.token_hash. */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token, true);
    }

    /**
     * Prüft die Zugangsdaten und legt eine Sitzung an. $user: Benutzername oder E-Mail-Adresse des Kontos
     * (Users::loginMatch).
     * Fehler: BAD_CREDENTIALS (unbekannt, falsch oder Konto gesperrt) oder LOCKED (zu viele Fehlversuche). Auch LOCKED
     * kostet eine Passwortprüfung; nach außen antwortet die Anmeldung darauf wie auf BAD_CREDENTIALS (AuthHandlers).
     * $userAgent: Kopfzeile User-Agent; gespeichert werden nur Browser und System (UserAgent::describe).
     *
     * @return array{uid:int,token:string,csrf:string}
     */
    public function login(string $user, string $pw, int $now, ?string $userAgent = null): array
    {
        [$where, $value] = Users::loginMatch($user);
        $st = $this->db->pdo()->prepare('select id, pw_hash, locked_until, disabled_at from users where ' . $where);
        $st->execute([$value]);
        $row = $st->fetch();
        if ($row === false) {
            // Rechenaufwand wie bei einem echten Konto gegen Zeit-Seitenkanäle.
            Password::verify(self::dummyHash(), $pw);
            throw AuthError::of(AuthError::BAD_CREDENTIALS);
        }
        $id = (int) $row['id'];
        $hash = (string) $row['pw_hash'];
        if ($row['disabled_at'] !== null) {
            // Gesperrtes Konto: Antwort und Aufwand wie bei falschem Passwort, nichts wird gezählt.
            Password::verify($hash, $pw);
            throw AuthError::of(AuthError::BAD_CREDENTIALS, $id);
        }
        // Gesperrt nach Fehlversuchen: nicht zählen, aber den Hash rechnen wie bei einer Prüfung, damit die Dauer nicht
        // verrät, dass es das Konto gibt (die Antwort gleicht der auf ein falsches Passwort). Das Ergebnis zählt nicht.
        if ($row['locked_until'] !== null && (int) $row['locked_until'] > $now) {
            Password::verify($hash, $pw);
            throw AuthError::of(AuthError::LOCKED, $id);
        }
        $this->afterLockCheck();
        if (!Password::verify($hash, $pw)) {
            throw $this->countFailure($id, $now);
        }
        // Ein Grund (string) statt der Sitzung: abgelehnt, nichts geschrieben (siehe resetFailures).
        $result = $this->db->tx(static function (PDO $pdo) use ($id, $hash, $now, $userAgent): array|string {
            return self::resetFailures($pdo, $id, $hash, $now) ?? self::open($pdo, $id, $now, $userAgent);
        });
        if (is_string($result)) {
            throw AuthError::of($result, $id);
        }
        return ['uid' => $id] + $result;
    }

    /**
     * Legt in einer laufenden Transaktion eine Sitzung für $uid an, ohne Passwortprüfung (Anmeldung, eingelöster Link)
     * und räumt dabei abgelaufene Sitzungen aller Konten ab. $userAgent: Kopfzeile User-Agent; gespeichert werden nur
     * Browser und System (UserAgent::describe).
     *
     * @return array{token:string,csrf:string}
     */
    public static function open(PDO $pdo, int $uid, int $now, ?string $userAgent): array
    {
        $token = self::randomToken();
        $csrf = self::randomToken();
        $ua = UserAgent::describe($userAgent);
        // Abgelaufene Sitzungen aller Konten gesammelt aufräumen (sonst verschwinden sie erst beim nächsten Aufruf).
        $del = $pdo->prepare('delete from web_sessions where expires_at <= ?');
        $del->bindValue(1, $now, PDO::PARAM_INT);
        $del->execute();
        $st = $pdo->prepare('insert into web_sessions (token_hash, user_id, csrf_token, created_at, expires_at,
            public_id, ua_browser, ua_system, last_seen_at) values (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $st->bindValue(1, self::hashToken($token), PDO::PARAM_LOB);
        $st->bindValue(2, $uid, PDO::PARAM_INT);
        $st->bindValue(3, $csrf);
        $st->bindValue(4, $now, PDO::PARAM_INT);
        $st->bindValue(5, $now + self::TTL, PDO::PARAM_INT);
        $st->bindValue(6, bin2hex(random_bytes(16)));
        $st->bindValue(7, $ua['browser']);
        $st->bindValue(8, $ua['system']);
        $st->bindValue(9, $now, PDO::PARAM_INT);
        $st->execute();
        return ['token' => $token, 'csrf' => $csrf];
    }

    /**
     * Nutzer, CSRF-Token, Rolle und Schalter „Team-Übersicht“ (Team\TeamView) zu einem Sitzungs-Token, bei jeder
     * Anfrage frisch aus users; abgelaufene Sitzungen werden gelöscht. Trägt „zuletzt aktiv“ nach, wenn der letzte
     * Eintrag mindestens SEEN_INTERVAL alt ist.
     *
     * @return array{uid:int,csrf:string,role:string,team_view:bool}|null
     */
    public function user(string $token, int $now): ?array
    {
        $st = $this->db->pdo()->prepare('select s.user_id, s.csrf_token, s.expires_at, s.last_seen_at, u.role, u.disabled_at, u.team_view
            from web_sessions s join users u on u.id = s.user_id where s.token_hash = ?');
        $st->bindValue(1, self::hashToken($token), PDO::PARAM_LOB);
        $st->execute();
        $row = $st->fetch();
        $st->closeCursor();
        if ($row === false || $row['disabled_at'] !== null) {
            return null;
        }
        if ((int) $row['expires_at'] <= $now) {
            $this->logout($token);
            return null;
        }
        if ($row['last_seen_at'] === null || $now - (int) $row['last_seen_at'] >= self::SEEN_INTERVAL) {
            // Nur ein Zeitstempel: Ist die Datenbank gerade gesperrt (SQLITE_BUSY), bleibt er alt, die Anfrage läuft
            // weiter, ohne auf die Sperre zu warten.
            $pdo = $this->db->pdo();
            $wait = (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn();
            $pdo->exec('PRAGMA busy_timeout = 0');
            try {
                $up = $pdo->prepare('update web_sessions set last_seen_at = ? where token_hash = ?');
                $up->bindValue(1, $now, PDO::PARAM_INT);
                $up->bindValue(2, self::hashToken($token), PDO::PARAM_LOB);
                $up->execute();
            } catch (PDOException) {
            } finally {
                $pdo->exec('PRAGMA busy_timeout = ' . $wait);
            }
        }
        return ['uid' => (int) $row['user_id'], 'csrf' => (string) $row['csrf_token'], 'role' => (string) $row['role'],
            'team_view' => (int) $row['team_view'] === 1];
    }

    /** Löscht die Sitzung; ein unbekanntes Token ist kein Fehler. */
    public function logout(string $token): void
    {
        $st = $this->db->pdo()->prepare('delete from web_sessions where token_hash = ?');
        $st->bindValue(1, self::hashToken($token), PDO::PARAM_LOB);
        $st->execute();
    }

    /**
     * Die laufenden Web-Anmeldungen des Nutzers, die eigene ($currentTokenHash, Rohbytes) zuerst, dann die zuletzt
     * aktiven. Ohne Token-Hash und CSRF-Token; Zeiten in Unix-Sekunden.
     *
     * @return list<array{id:string,browser:string,system:string,created_at:int,last_seen_at:int,current:bool}>
     */
    public function list(int $uid, string $currentTokenHash, int $now): array
    {
        $st = $this->db->pdo()->prepare('select token_hash, public_id, ua_browser, ua_system, created_at,
            coalesce(last_seen_at, created_at) as last_seen_at from web_sessions
            where user_id = ? and expires_at > ? and public_id is not null');
        $st->bindValue(1, $uid, PDO::PARAM_INT);
        $st->bindValue(2, $now, PDO::PARAM_INT);
        $st->execute();
        $out = [];
        foreach ($st->fetchAll() as $row) {
            $out[] = [
                'id' => (string) $row['public_id'],
                'browser' => (string) $row['ua_browser'],
                'system' => (string) $row['ua_system'],
                'created_at' => (int) $row['created_at'],
                'last_seen_at' => (int) $row['last_seen_at'],
                'current' => hash_equals((string) $row['token_hash'], $currentTokenHash),
            ];
        }
        usort($out, static fn(array $a, array $b): int => [$b['current'], $b['last_seen_at'], $b['created_at'], $a['id']]
            <=> [$a['current'], $a['last_seen_at'], $a['created_at'], $b['id']]);
        return $out;
    }

    /**
     * Meldet eine einzelne laufende Sitzung des Nutzers ab. REVOKED: beendet; CURRENT: das ist die eigene
     * ($currentTokenHash), sie bleibt (Abmelden geht über logout); UNKNOWN: keine laufende Sitzung dieses Nutzers.
     */
    public function revokeOne(int $uid, string $publicId, string $currentTokenHash, int $now): string
    {
        $st = $this->db->pdo()->prepare('select token_hash from web_sessions where user_id = ? and public_id = ? and expires_at > ?');
        $st->bindValue(1, $uid, PDO::PARAM_INT);
        $st->bindValue(2, $publicId);
        $st->bindValue(3, $now, PDO::PARAM_INT);
        $st->execute();
        $hash = $st->fetchColumn();
        if ($hash === false) {
            return self::UNKNOWN;
        }
        if (hash_equals((string) $hash, $currentTokenHash)) {
            return self::CURRENT;
        }
        $del = $this->db->pdo()->prepare('delete from web_sessions where user_id = ? and public_id = ?');
        $del->bindValue(1, $uid, PDO::PARAM_INT);
        $del->bindValue(2, $publicId);
        $del->execute();
        return $del->rowCount() > 0 ? self::REVOKED : self::UNKNOWN;
    }

    /** Beendet alle Sitzungen des Nutzers außer $keepTokenHash (Rohbytes; null: alle) und liefert ihre Anzahl. */
    public function revoke(int $uid, ?string $keepTokenHash): int
    {
        return self::revokeWith($this->db->pdo(), $uid, $keepTokenHash);
    }

    /**
     * Prüft das aktuelle Passwort nach denselben Regeln wie die Anmeldung (Fehlversuch zählt, während einer
     * Sperre wird nicht geprüft), setzt das neue und beendet alle Sitzungen außer $keepTokenHash.
     * Fehler: PASSWORD_TOO_SHORT, UNKNOWN_USER, LOCKED, BAD_CREDENTIALS.
     */
    public function changePassword(int $uid, string $current, string $next, ?string $keepTokenHash, int $now): void
    {
        Users::checkLength($next);
        $hash = $this->checkCurrent($uid, $current, $now);
        $newHash = Password::hash($next);
        $refused = $this->db->tx(static function (PDO $pdo) use ($uid, $hash, $newHash, $now, $keepTokenHash): ?string {
            $refused = self::resetFailures($pdo, $uid, $hash, $now);
            if ($refused !== null) {
                return $refused;
            }
            $pdo->prepare('update users set pw_hash = ? where id = ?')->execute([$newHash, $uid]);
            self::revokeWith($pdo, $uid, $keepTokenHash);
            return null;
        });
        if ($refused !== null) {
            throw AuthError::of($refused);
        }
    }

    /**
     * Ändert den eigenen Benutzernamen nach Prüfung des aktuellen Passworts (Regeln wie changePassword). Sitzungen,
     * Geräte und Zahlen hängen an der ID und bleiben; angemeldet wird danach nur mit dem neuen Namen.
     * Fehler: INVALID_USERNAME (vor der Passwortprüfung, zählt nicht), UNKNOWN_USER, LOCKED, BAD_CREDENTIALS,
     * USERNAME_TAKEN (erst nach richtigem Passwort, damit niemand ohne Passwort vergebene Namen erfährt).
     */
    public function changeUsername(int $uid, string $current, string $username, int $now): void
    {
        Users::checkName($username);
        $hash = $this->checkCurrent($uid, $current, $now);
        $refused = $this->db->tx(static function (PDO $pdo) use ($uid, $hash, $username, $now): ?string {
            $refused = self::resetFailures($pdo, $uid, $hash, $now);
            if ($refused !== null) {
                return $refused;
            }
            // USERNAME_TAKEN wird geworfen, Database::tx rollt dann auch das Zurücksetzen der Fehlversuche zurück.
            Users::rename($pdo, $uid, $username);
            return null;
        });
        if ($refused !== null) {
            throw AuthError::of($refused);
        }
    }

    /**
     * Bestätigt eine Änderung mit dem aktuellen Passwort (Regeln wie changePassword: Fehlversuch zählt, während einer
     * Sperre wird nicht geprüft; bei Erfolg ist der Fehlerzähler zurückgesetzt). Ändert sonst nichts; für Änderungen
     * außerhalb dieser Klasse, etwa die eigene E-Mail-Adresse. Fehler: UNKNOWN_USER, LOCKED, BAD_CREDENTIALS.
     */
    public function confirmPassword(int $uid, string $current, int $now): void
    {
        $hash = $this->checkCurrent($uid, $current, $now);
        $refused = $this->db->tx(static fn(PDO $pdo): ?string => self::resetFailures($pdo, $uid, $hash, $now));
        if ($refused !== null) {
            throw AuthError::of($refused, $uid);
        }
    }

    /**
     * Prüft das aktuelle Passwort von $uid wie die Anmeldung (während einer Sperre nicht, ein Fehlversuch zählt) und
     * liefert den geprüften Hash; der Aufrufer bestätigt ihn in seiner Schreibtransaktion mit resetFailures.
     * Fehler: UNKNOWN_USER, LOCKED, BAD_CREDENTIALS.
     */
    private function checkCurrent(int $uid, string $current, int $now): string
    {
        $st = $this->db->pdo()->prepare('select pw_hash, locked_until from users where id = ?');
        $st->execute([$uid]);
        $row = $st->fetch();
        if ($row === false) {
            throw AuthError::of(AuthError::UNKNOWN_USER);
        }
        if ($row['locked_until'] !== null && (int) $row['locked_until'] > $now) {
            throw AuthError::of(AuthError::LOCKED);
        }
        $this->afterLockCheck();
        $hash = (string) $row['pw_hash'];
        if (!Password::verify($hash, $current)) {
            throw $this->countFailure($uid, $now);
        }
        return $hash;
    }

    public static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * Zählt einen Fehlversuch in einer Anweisung; beim zehnten wird gesperrt. Läuft die Sperre bereits ab,
     * beginnt die Zählung neu; eine aktive Sperre bleibt unberührt. Liefert den passenden Fehler.
     */
    private function countFailure(int $id, int $now): AuthError
    {
        $st = $this->db->pdo()->prepare('update users set
            failed_logins = case when locked_until is not null then 1 else failed_logins + 1 end,
            locked_until = case when (case when locked_until is not null then 1 else failed_logins + 1 end) >= :max
                then :until else null end
            where id = :id and (locked_until is null or locked_until <= :now)');
        // Als Zahlen binden: execute([...]) bindet Text, und in SQLite ist jede Zahl kleiner als Text.
        foreach (['max' => self::MAX_FAILED_LOGINS, 'until' => $now + self::LOCK_DURATION, 'id' => $id, 'now' => $now] as $k => $v) {
            $st->bindValue($k, $v, PDO::PARAM_INT);
        }
        $st->execute();
        // Keine Zeile: Sperre ist inzwischen aktiv, Antwort wie bei richtigem Passwort.
        return AuthError::of($st->rowCount() === 0 ? AuthError::LOCKED : AuthError::BAD_CREDENTIALS, $id);
    }

    /**
     * In der Schreibtransaktion: Ist inzwischen eine Sperre aktiv, LOCKED. Ist das Konto gesperrt oder hat sich
     * der Hash seit der Prüfung geändert (Reset oder Passwortwechsel dazwischen), BAD_CREDENTIALS wie bei falschem
     * Passwort, damit nichts mit dem alten Passwort gelingt. Sonst wird der Fehlerzähler zurückgesetzt (null).
     * Liefert den Grund statt zu werfen: Der Aufrufer wirft ihn erst nach der Transaktion, die normal endet (vor
     * dem Grund ist nichts geschrieben). Database::tx rollte bei einer Exception ebenso sauber zurück.
     */
    private static function resetFailures(PDO $pdo, int $id, string $checkedHash, int $now): ?string
    {
        $st = $pdo->prepare('select pw_hash, locked_until, disabled_at from users where id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        if ($row === false) {
            return AuthError::BAD_CREDENTIALS;
        }
        if ($row['locked_until'] !== null && (int) $row['locked_until'] > $now) {
            return AuthError::LOCKED;
        }
        if ($row['disabled_at'] !== null || !hash_equals((string) $row['pw_hash'], $checkedHash)) {
            return AuthError::BAD_CREDENTIALS;
        }
        $pdo->prepare('update users set failed_logins = 0, locked_until = null where id = ?')->execute([$id]);
        return null;
    }

    private static function revokeWith(PDO $pdo, int $uid, ?string $keepTokenHash): int
    {
        if ($keepTokenHash === null) {
            $st = $pdo->prepare('delete from web_sessions where user_id = ?');
            $st->bindValue(1, $uid, PDO::PARAM_INT);
        } else {
            $st = $pdo->prepare('delete from web_sessions where user_id = ? and token_hash <> ?');
            $st->bindValue(1, $uid, PDO::PARAM_INT);
            $st->bindValue(2, $keepTokenHash, PDO::PARAM_LOB);
        }
        $st->execute();
        return $st->rowCount();
    }

    private function afterLockCheck(): void
    {
        if ($this->afterLockCheck !== null) {
            ($this->afterLockCheck)();
        }
    }

    /**
     * Fester Hash für unbekannte Nutzer mit denselben Parametern wie Password::hash, fest eingetragen,
     * weil jede PHP-Anfrage neu beginnt und ein frisch berechneter Hash den Aufwand verdoppeln würde. In den Tests
     * (Password::useTestCostInTests) einmal je Prozess mit den kleinen Test-Parametern berechnet.
     */
    private static function dummyHash(): string
    {
        if (Password::testCostActive()) {
            static $testHash = null;
            return $testHash ??= Password::hash('dummy-' . bin2hex(random_bytes(8)));
        }
        return PASSWORD_ARGON2_PROVIDER === 'standard'
            ? '$argon2id$v=19$m=65536,t=3,p=2$ZUJvcWp3MHBlMi53TjRhWQ$wjziZWCjalNhIvW+2R1Ix1LynwIm3JwJUHikZGhMJF0'
            : '$argon2id$v=19$m=65536,t=3,p=1$Wjg3bGlwSjNZd1pvWGJHZg$3aBup+n63UO1M0o/aSlljN4FQBGuugkfGmNIyYnmOKo';
    }
}
