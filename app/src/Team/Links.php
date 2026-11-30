<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use Closure;
use PDO;
use Tokenlore\Auth\AuthError;
use Tokenlore\Auth\Password;
use Tokenlore\Auth\Sessions;
use Tokenlore\Auth\Users;
use Tokenlore\Db\Database;

// Links zum Einladen und Zurücksetzen (Tabelle account_links, Umstellung 0008). Der Admin erzeugt einen Link mit einem
// Code aus 6 Ziffern und gibt beides weiter; wer beides hat, wählt beim Einlösen sein Passwort (bei der Einladung auch
// seinen Benutzernamen) und ist danach angemeldet. Den Code gibt der Admin auf einem anderen Weg weiter als den Link:
// Wer nur den Link abfängt, hat höchstens MAX_FAILURES Versuche bei einer Million Möglichkeiten.
//
// Gespeichert sind nur Prüfwerte (siehe 0008_account_links.sql); Link und Code zeigt die Antwort beim Anlegen ein
// einziges Mal. Ungültig wird ein Link durch Einlösen (Eintrag sofort gelöscht), Ablauf, Zurückziehen, MAX_FAILURES
// falsche Codes oder einen neuen Link (Einladung: dieselbe Zeile mit neuem Token; Zurücksetzen: die alte Zeile wird
// gelöscht). Ungültig gewordene stehen KEEP_ENDED Sekunden in der Liste des Admins, danach löscht purge() sie beim
// nächsten Aufruf von Liste, Anlegen, Prüfen oder Einlösen, ohne Cron.
//
// Für den Admin und für gesperrte Konten gibt es keinen Link zum Zurücksetzen; wird ein Konto gesperrt oder Admin,
// löschen Members::disable, Members::transfer und Setup\Recovery::finish seine Links in ihrer Transaktion (dropResets).
final class Links
{
    public const INVITE_TTL = 7 * 86400;
    public const RESET_TTL = 86400;
    public const MAX_FAILURES = 5;
    /** So lange (Sekunden) steht ein ungültig gewordener Link noch in der Liste. */
    public const KEEP_ENDED = 7 * 86400;
    /** Höchstlänge der Notiz in Zeichen. */
    public const NOTE_MAX = 64;

    public const OPEN = 'open';
    public const EXPIRED = 'expired';
    public const FAILURES = 'failures';
    public const REVOKED = 'revoked';

    private const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{43}\z/';

    private readonly Closure $clock;
    private readonly ?Closure $afterCodeCheck;

    /**
     * @param (callable(): int)|null $clock Unix-Sekunden (Standard: time())
     * @param (callable(): void)|null $afterCodeCheck Test-Haken zwischen Prüfen und Zählen eines falschen Codes
     */
    public function __construct(private readonly Database $db, ?callable $clock = null, ?callable $afterCodeCheck = null)
    {
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
        $this->afterCodeCheck = $afterCodeCheck === null ? null : Closure::fromCallable($afterCodeCheck);
    }

    /**
     * Neue Einladung mit freiwilliger Notiz (getrimmt; leer: keine). Fehler: LinkError NOTE_INVALID.
     *
     * @return array{id:int,kind:string,token:string,code:string,expires_at:int}
     */
    public function invite(int $by, ?string $note): array
    {
        $note = self::note($note);
        $now = ($this->clock)();
        [$token, $code, $tokenHash, $codeHash] = self::secrets();
        $id = $this->db->tx(static function (PDO $pdo) use ($by, $note, $now, $tokenHash, $codeHash): int {
            self::purgeWith($pdo, $now);
            $st = $pdo->prepare("insert into account_links (kind, token_hash, code_hash, note, created_by, created_at, expires_at)
                values ('invite', ?, ?, ?, ?, ?, ?)");
            self::bindAll($st, [$tokenHash, $codeHash, $note, $by, $now, $now + self::INVITE_TTL], [0, 1]);
            $st->execute();
            return (int) $pdo->lastInsertId();
        });
        return self::issued($id, 'invite', $token, $code, $now + self::INVITE_TTL);
    }

    /**
     * Neuer Link zum Zurücksetzen für das Konto $uid; ein offener oder ungültig gewordener Link desselben Kontos wird
     * ersetzt (gelöscht). Fehler: AuthError UNKNOWN_USER, LinkError FOR_ADMIN, FOR_DISABLED.
     *
     * @return array{id:int,kind:string,token:string,code:string,expires_at:int}
     */
    public function reset(int $by, int $uid): array
    {
        $now = ($this->clock)();
        [$token, $code, $tokenHash, $codeHash] = self::secrets();
        $id = $this->db->tx(static function (PDO $pdo) use ($by, $uid, $now, $tokenHash, $codeHash): int {
            self::purgeWith($pdo, $now);
            $st = $pdo->prepare('select role, disabled_at from users where id = ?');
            $st->execute([$uid]);
            $user = $st->fetch();
            $st->closeCursor();
            if ($user === false) {
                throw AuthError::of(AuthError::UNKNOWN_USER);
            }
            if ($user['role'] === 'admin') {
                throw new LinkError(LinkError::FOR_ADMIN);
            }
            if ($user['disabled_at'] !== null) {
                throw new LinkError(LinkError::FOR_DISABLED);
            }
            self::dropResets($pdo, $uid);
            $st = $pdo->prepare("insert into account_links (kind, token_hash, code_hash, user_id, created_by, created_at, expires_at)
                values ('reset', ?, ?, ?, ?, ?, ?)");
            self::bindAll($st, [$tokenHash, $codeHash, $uid, $by, $now, $now + self::RESET_TTL], [0, 1]);
            $st->execute();
            return (int) $pdo->lastInsertId();
        });
        return self::issued($id, 'reset', $token, $code, $now + self::RESET_TTL);
    }

    /**
     * „Neuen Link erzeugen“ für den Link $id, auch wenn er schon ungültig ist: der alte gilt nicht mehr, der neue hat
     * volle Frist und null Fehlversuche. Eine Einladung behält ID und Notiz; beim Zurücksetzen ist es ein neuer Link
     * für dasselbe Konto (reset). Fehler: LinkError UNKNOWN; beim Zurücksetzen wie reset.
     *
     * @return array{id:int,kind:string,token:string,code:string,expires_at:int}
     */
    public function renew(int $by, int $id): array
    {
        $st = $this->db->pdo()->prepare('select kind, user_id from account_links where id = ?');
        $st->execute([$id]);
        $link = $st->fetch();
        $st->closeCursor();
        if ($link === false) {
            throw new LinkError(LinkError::UNKNOWN);
        }
        if ($link['kind'] === 'reset') {
            return $this->reset($by, (int) $link['user_id']);
        }
        $now = ($this->clock)();
        [$token, $code, $tokenHash, $codeHash] = self::secrets();
        $found = $this->db->tx(static function (PDO $pdo) use ($id, $by, $now, $tokenHash, $codeHash): bool {
            $st = $pdo->prepare('update account_links set token_hash = ?, code_hash = ?, created_by = ?, created_at = ?, expires_at = ?,
                failed_attempts = 0, ended_at = null, ended_reason = null where id = ? and kind = \'invite\'');
            self::bindAll($st, [$tokenHash, $codeHash, $by, $now, $now + self::INVITE_TTL, $id], [0, 1]);
            $st->execute();
            return $st->rowCount() > 0;
        });
        if (!$found) {
            // Zwischen Lesen und Schreiben eingelöst oder aufgeräumt.
            throw new LinkError(LinkError::UNKNOWN);
        }
        return self::issued($id, 'invite', $token, $code, $now + self::INVITE_TTL);
    }

    /** „Zurückziehen“: der offene Link $id gilt nicht mehr. Fehler: LinkError UNKNOWN, NOT_OPEN (schon ungültig). */
    public function revoke(int $id): void
    {
        $now = ($this->clock)();
        $this->db->tx(static function (PDO $pdo) use ($id, $now): void {
            $st = $pdo->prepare("update account_links set ended_at = :now, ended_reason = 'revoked'
                where id = :id and ended_at is null and expires_at > :now");
            self::bindAll($st, ['now' => $now, 'id' => $id]);
            $st->execute();
            if ($st->rowCount() > 0) {
                return;
            }
            $exists = $pdo->prepare('select 1 from account_links where id = ?');
            $exists->execute([$id]);
            throw new LinkError($exists->fetchColumn() === false ? LinkError::UNKNOWN : LinkError::NOT_OPEN);
        });
    }

    /**
     * Alle Links für die Seite Mitglieder (räumt vorher auf), nach Anlegedatum. status: open, expired, failures oder
     * revoked; ended_at: seit wann ungültig (bei expired der Ablauf), null wenn offen. Links eines Kontos, das Admin
     * oder gesperrt ist, fehlen. Zeiten als RFC 3339 in UTC.
     *
     * @return list<array{id:int,kind:string,user_id:?int,note:?string,status:string,created_at:string,expires_at:string,ended_at:?string}>
     */
    public function list(): array
    {
        $now = ($this->clock)();
        $this->purge();
        $rows = $this->db->pdo()->query("select l.id, l.kind, l.user_id, l.note, l.created_at, l.expires_at, l.ended_at, l.ended_reason
            from account_links l left join users u on u.id = l.user_id
            where l.kind = 'invite' or (u.role = 'member' and u.disabled_at is null)
            order by l.created_at, l.id")->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $ended = $row['ended_at'] !== null ? (int) $row['ended_at'] : null;
            $expires = (int) $row['expires_at'];
            $status = match (true) {
                $ended !== null => (string) $row['ended_reason'],
                $expires <= $now => self::EXPIRED,
                default => self::OPEN,
            };
            $endedAt = $ended ?? ($status === self::EXPIRED ? $expires : null);
            $out[] = [
                'id' => (int) $row['id'],
                'kind' => (string) $row['kind'],
                'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
                'note' => $row['note'] === null ? null : (string) $row['note'],
                'status' => $status,
                'created_at' => Members::iso((int) $row['created_at']),
                'expires_at' => Members::iso($expires),
                'ended_at' => $endedAt === null ? null : Members::iso($endedAt),
            ];
        }
        return $out;
    }

    /**
     * Was die Seite eines Links zeigt: Art und Name (Einladung: die Notiz oder null; Zurücksetzen: der Benutzername).
     * Räumt vorher auf. Fehler: LinkError GONE, für jeden ungültigen oder unbekannten Link gleich.
     *
     * @return array{kind:string,name:?string}
     */
    public function check(string $token): array
    {
        $this->purge();
        $link = $this->findOpen($this->db->pdo(), $token, ($this->clock)());
        if ($link === null) {
            throw new LinkError(LinkError::GONE);
        }
        return ['kind' => $link['kind'], 'name' => $link['kind'] === 'invite' ? $link['note'] : $link['username']];
    }

    /**
     * Löst den Link ein. Einladung: legt das Konto $username als Mitglied an. Zurücksetzen: $username zählt nicht; setzt
     * das Passwort, hebt die Sperre nach Fehlversuchen auf, beendet alle Web-Sitzungen des Kontos und merkt den
     * Zeitpunkt (users.password_reset_at); Geräte bleiben. In beiden Fällen ist der Link danach gelöscht und eine neue
     * Sitzung angelegt (wie Sessions::login), alles in einer Transaktion.
     *
     * Reihenfolge: Link gültig (sonst GONE), dann Form von Name und Passwort (AuthError INVALID_USERNAME,
     * PASSWORD_TOO_SHORT; kein Fehlversuch), dann der Code (falsch: LinkError WRONG_CODE, zählt; beim MAX_FAILURES-ten
     * ist der Link verbraucht), erst dann der teure Passwort-Hash und zuletzt der Name (AuthError USERNAME_TAKEN; kein
     * Fehlversuch, die Einladung bleibt gültig).
     *
     * @param string|null $userAgent Kopfzeile User-Agent für die neue Sitzung
     * @return array{uid:int,kind:string,token:string,csrf:string}
     */
    public function redeem(string $token, string $code, string $username, string $password, ?string $userAgent = null): array
    {
        $now = ($this->clock)();
        $this->purge();
        $link = $this->findOpen($this->db->pdo(), $token, $now);
        if ($link === null) {
            throw new LinkError(LinkError::GONE);
        }
        $invite = $link['kind'] === 'invite';
        if ($invite) {
            Users::checkName($username);
        }
        Users::checkLength($password);
        if (!hash_equals($link['code_hash'], self::codeHash($token, $code))) {
            if ($this->afterCodeCheck !== null) {
                ($this->afterCodeCheck)();
            }
            $left = $this->countFailure($link['id'], $token, $now);
            throw new LinkError(LinkError::WRONG_CODE, $left, $link['id']);
        }
        $hash = Password::hash($password);
        return $this->db->tx(function (PDO $pdo) use ($token, $now, $invite, $username, $hash, $userAgent): array {
            // Erneut in der Schreibtransaktion: zwei gleichzeitige Einlösungen gelingen nur einmal, und ein inzwischen
            // ersetzter, zurückgezogener oder verbrauchter Link gilt nicht mehr.
            $link = $this->findOpen($pdo, $token, $now);
            if ($link === null) {
                throw new LinkError(LinkError::GONE);
            }
            if ($invite) {
                $uid = Users::insert($pdo, $username, $hash);
            } else {
                $uid = (int) $link['user_id'];
                $st = $pdo->prepare('update users set pw_hash = ?, failed_logins = 0, locked_until = null, password_reset_at = ? where id = ?');
                self::bindAll($st, [$hash, $now, $uid]);
                $st->execute();
                $pdo->prepare('delete from web_sessions where user_id = ?')->execute([$uid]);
            }
            $pdo->prepare('delete from account_links where id = ?')->execute([$link['id']]);
            return ['uid' => $uid, 'kind' => $link['kind']] + Sessions::open($pdo, $uid, $now, $userAgent);
        });
    }

    /** Löscht Links, die seit mindestens KEEP_ENDED Sekunden ungültig sind. */
    public function purge(): void
    {
        $now = ($this->clock)();
        $this->db->tx(static fn(PDO $pdo) => self::purgeWith($pdo, $now));
    }

    /** In einer laufenden Transaktion: löscht die Links zum Zurücksetzen des Kontos $uid (gesperrt, Admin geworden, ersetzt). */
    public static function dropResets(PDO $pdo, int $uid): void
    {
        $st = $pdo->prepare("delete from account_links where kind = 'reset' and user_id = ?");
        $st->bindValue(1, $uid, PDO::PARAM_INT);
        $st->execute();
    }

    private static function purgeWith(PDO $pdo, int $now): void
    {
        $st = $pdo->prepare('delete from account_links where coalesce(ended_at, expires_at) <= ?');
        $st->bindValue(1, $now - self::KEEP_ENDED, PDO::PARAM_INT);
        $st->execute();
    }

    /**
     * Der offene Link zu $token mit dem Benutzernamen des Kontos (beim Zurücksetzen); null, wenn er nicht gilt. Ein
     * Link zum Zurücksetzen gilt nur für ein aktives Mitglied, auch wenn ein Konto am Code vorbei gesperrt wurde.
     *
     * @return array{id:int,kind:string,code_hash:string,user_id:?int,note:?string,username:?string}|null
     */
    private function findOpen(PDO $pdo, string $token, int $now): ?array
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }
        $st = $pdo->prepare("select l.id, l.kind, l.code_hash, l.user_id, l.note, u.username from account_links l
            left join users u on u.id = l.user_id
            where l.token_hash = :hash and l.ended_at is null and l.expires_at > :now and l.failed_attempts < :max
              and (l.kind = 'invite' or (u.role = 'member' and u.disabled_at is null))");
        $st->bindValue(':hash', hash('sha256', $token, true), PDO::PARAM_LOB);
        $st->bindValue(':now', $now, PDO::PARAM_INT);
        $st->bindValue(':max', self::MAX_FAILURES, PDO::PARAM_INT);
        $st->execute();
        $row = $st->fetch();
        $st->closeCursor();
        if ($row === false) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'code_hash' => (string) $row['code_hash'],
            'user_id' => $row['user_id'] === null ? null : (int) $row['user_id'],
            'note' => $row['note'] === null ? null : (string) $row['note'],
            'username' => $row['username'] === null ? null : (string) $row['username'],
        ];
    }

    /**
     * Zählt einen falschen Code für den Link $id mit dem Token $token; beim MAX_FAILURES-ten ist der Link verbraucht.
     * Liefert die verbleibenden Versuche. Gezählt wird nur, solange $token noch zum Link gehört: Hat der Admin die
     * Einladung seit dem Prüfen erneuert (dieselbe ID, neuer Token), bekommt der neue Link keinen Fehlversuch.
     */
    private function countFailure(int $id, string $token, int $now): int
    {
        $tokenHash = hash('sha256', $token, true);
        return $this->db->tx(static function (PDO $pdo) use ($id, $tokenHash, $now): int {
            $st = $pdo->prepare("update account_links set failed_attempts = failed_attempts + 1,
                ended_at = case when failed_attempts + 1 >= :max then :now end,
                ended_reason = case when failed_attempts + 1 >= :max then 'failures' end
                where id = :id and token_hash = :hash and ended_at is null");
            self::bindAll($st, ['max' => self::MAX_FAILURES, 'now' => $now, 'id' => $id, 'hash' => $tokenHash], ['hash']);
            $st->execute();
            $left = $pdo->prepare('select failed_attempts from account_links where id = ? and token_hash = ?');
            self::bindAll($left, [$id, $tokenHash], [1]);
            $left->execute();
            $failed = $left->fetchColumn();
            // Inzwischen gelöscht oder ersetzt (eingelöst, neuer Link): keine Versuche mehr mit diesem Token.
            return $failed === false ? 0 : max(0, self::MAX_FAILURES - (int) $failed);
        });
    }

    /** Getrimmte Notiz oder null; Fehler NOTE_INVALID bei mehr als NOTE_MAX Zeichen, Steuerzeichen oder kaputtem UTF-8. */
    private static function note(?string $note): ?string
    {
        $note = trim($note ?? '');
        if ($note === '') {
            return null;
        }
        if (preg_match('/^[^\p{Cc}]*\z/u', $note) !== 1 || mb_strlen($note, 'UTF-8') > self::NOTE_MAX) {
            throw new LinkError(LinkError::NOTE_INVALID);
        }
        return $note;
    }

    /** @return array{string,string,string,string} Token, Code, und ihre Prüfwerte */
    private static function secrets(): array
    {
        $token = Sessions::randomToken();
        $code = sprintf('%06d', random_int(0, 999_999));
        return [$token, $code, hash('sha256', $token, true), self::codeHash($token, $code)];
    }

    /** Prüfwert des Codes mit dem Token als Schlüssel: aus der Datenbank allein nicht durchzuprobieren. */
    private static function codeHash(string $token, string $code): string
    {
        return hash_hmac('sha256', $code, $token, true);
    }

    /** @return array{id:int,kind:string,token:string,code:string,expires_at:int} */
    private static function issued(int $id, string $kind, string $token, string $code, int $expires): array
    {
        return ['id' => $id, 'kind' => $kind, 'token' => $token, 'code' => $code, 'expires_at' => $expires];
    }

    /**
     * Bindet Werte mit passendem Typ: Zahlen als INTEGER (in SQLite ist jede Zahl kleiner als Text), Prüfwerte als BLOB
     * (ein Prüfwert als Text fände den BLOB in der Tabelle nicht).
     *
     * @param array<int|string,int|string|null> $values Liste (Platzhalter ?) oder Name => Wert (:name)
     * @param list<int|string> $blobs Schlüssel in $values, die Prüfwerte (Rohbytes) sind
     */
    private static function bindAll(\PDOStatement $st, array $values, array $blobs = []): void
    {
        $list = array_is_list($values);
        foreach ($values as $k => $v) {
            $type = match (true) {
                in_array($k, $blobs, true) => PDO::PARAM_LOB,
                $v === null => PDO::PARAM_NULL,
                is_int($v) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };
            $st->bindValue($list ? $k + 1 : ':' . $k, $v, $type);
        }
    }
}
