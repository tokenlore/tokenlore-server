<?php

declare(strict_types=1);

namespace Tokenlore\Email;

use PDO;

// Codes per Mail (Tabelle account_codes, Umstellung 0009): 8 Zeichen aus Großbuchstaben und Ziffern ohne verwechselbare
// Zeichen (kein 0/O, 1/I/L), angezeigt als XXXX-XXXX. Beim Eintippen sind Groß- und Kleinschreibung, Bindestriche und
// Leerraum egal (normalize). Ein Code gilt TTL Sekunden und verfällt nach MAX_FAILURES falschen Versuchen; höchstens
// einer je Konto und Zweck, ein neuer ersetzt den alten.
//
// Gespeichert ist nur HMAC-SHA256(Code, Salz) mit zufälligem Salz je Code. Grenze: Wer die Datenbank liest, kann die
// 31^8 Möglichkeiten eines Codes in seiner Frist durchprobieren; er hält dann aber ohnehin alle Daten des Servers.
//
// Alle Methoden laufen in einer Transaktion des Aufrufers (PDO): Ausstellen gehört zum Belegen der Grenze
// (CodeQuota), Einlösen zur Änderung, die der Code freigibt (etwa die Adresse bestätigen).
final class Codes
{
    public const CONFIRM = 'confirm';
    public const RESET = 'reset';
    public const PURPOSES = [self::CONFIRM, self::RESET];

    /** Gültigkeit in Sekunden (15 Minuten), für beide Zwecke. */
    public const TTL = 15 * 60;
    public const MAX_FAILURES = 5;
    public const LENGTH = 8;
    /** Ohne 0, O, 1, I und L: 31 Zeichen. */
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private function __construct()
    {
    }

    /**
     * Neuer Code für $uid und $purpose; ersetzt einen früheren desselben Zwecks. Räumt abgelaufene Codes aller Konten ab.
     * Liefert den Code ohne Bindestrich (format() für die Anzeige).
     */
    public static function issue(PDO $pdo, int $uid, string $purpose, int $now): string
    {
        self::checkPurpose($purpose);
        $code = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }
        $salt = random_bytes(16);
        self::purge($pdo, $now);
        $del = $pdo->prepare('delete from account_codes where user_id = ? and purpose = ?');
        $del->bindValue(1, $uid, PDO::PARAM_INT);
        $del->bindValue(2, $purpose);
        $del->execute();
        $st = $pdo->prepare('insert into account_codes (user_id, purpose, code_hash, salt, created_at, expires_at) values (?, ?, ?, ?, ?, ?)');
        $st->bindValue(1, $uid, PDO::PARAM_INT);
        $st->bindValue(2, $purpose);
        $st->bindValue(3, self::hash($code, $salt), PDO::PARAM_LOB);
        $st->bindValue(4, $salt, PDO::PARAM_LOB);
        $st->bindValue(5, $now, PDO::PARAM_INT);
        $st->bindValue(6, $now + self::TTL, PDO::PARAM_INT);
        $st->execute();
        return $code;
    }

    /**
     * Löst den Code $input für $uid und $purpose ein: true und gelöscht, wenn er stimmt, gilt und das Konto nicht gesperrt
     * ist. Sonst false; ein falscher Code zählt als Fehlversuch (beim MAX_FAILURES-ten ist der Code verbraucht). Ob es
     * gar keinen Code gab, abgelaufen oder falsch: dieselbe Antwort.
     */
    public static function redeem(PDO $pdo, int $uid, string $purpose, string $input, int $now): bool
    {
        $id = self::match($pdo, $uid, $purpose, $input, $now);
        if ($id === null) {
            return false;
        }
        $del = $pdo->prepare('delete from account_codes where id = ?');
        $del->bindValue(1, $id, PDO::PARAM_INT);
        $del->execute();
        return true;
    }

    /**
     * Prüft den Code wie redeem, verbraucht ihn aber nicht („Code prüfen“ vor dem neuen Passwort). Ein falscher zählt
     * ebenso als Fehlversuch; wer ihn so durchprobiert, stößt an dieselbe Grenze MAX_FAILURES.
     */
    public static function check(PDO $pdo, int $uid, string $purpose, string $input, int $now): bool
    {
        return self::match($pdo, $uid, $purpose, $input, $now) !== null;
    }

    /** ID des passenden Codes oder null; ein falscher zählt als Fehlversuch (gemeinsamer Teil von redeem und check). */
    private static function match(PDO $pdo, int $uid, string $purpose, string $input, int $now): ?int
    {
        self::checkPurpose($purpose);
        $st = $pdo->prepare('select c.id, c.code_hash, c.salt from account_codes c join users u on u.id = c.user_id
            where c.user_id = ? and c.purpose = ? and c.expires_at > ? and c.failed_attempts < ? and u.disabled_at is null');
        $st->bindValue(1, $uid, PDO::PARAM_INT);
        $st->bindValue(2, $purpose);
        $st->bindValue(3, $now, PDO::PARAM_INT);
        $st->bindValue(4, self::MAX_FAILURES, PDO::PARAM_INT);
        $st->execute();
        $row = $st->fetch();
        $st->closeCursor();
        if ($row === false) {
            return null;
        }
        $id = (int) $row['id'];
        if (!hash_equals((string) $row['code_hash'], self::hash(self::normalize($input), (string) $row['salt']))) {
            $up = $pdo->prepare('update account_codes set failed_attempts = failed_attempts + 1 where id = ?');
            $up->bindValue(1, $id, PDO::PARAM_INT);
            $up->execute();
            return null;
        }
        return $id;
    }

    /** Löscht die Codes von $uid (alle Zwecke oder nur $purpose): Konto gesperrt, Adresse vom Admin geändert. */
    public static function drop(PDO $pdo, int $uid, ?string $purpose = null): void
    {
        $st = $pdo->prepare('delete from account_codes where user_id = ?' . ($purpose === null ? '' : ' and purpose = ?'));
        $st->bindValue(1, $uid, PDO::PARAM_INT);
        if ($purpose !== null) {
            self::checkPurpose($purpose);
            $st->bindValue(2, $purpose);
        }
        $st->execute();
    }

    /** Eingabe in die gespeicherte Form: Großbuchstaben, ohne Bindestriche und Leerraum. */
    public static function normalize(string $input): string
    {
        return strtoupper((string) preg_replace('/[\s\-]+/u', '', $input));
    }

    /** Anzeigeform XXXX-XXXX. */
    public static function format(string $code): string
    {
        return substr($code, 0, 4) . '-' . substr($code, 4);
    }

    private static function hash(string $code, string $salt): string
    {
        return hash_hmac('sha256', $code, $salt, true);
    }

    private static function purge(PDO $pdo, int $now): void
    {
        $st = $pdo->prepare('delete from account_codes where expires_at <= ? or failed_attempts >= ?');
        $st->bindValue(1, $now, PDO::PARAM_INT);
        $st->bindValue(2, self::MAX_FAILURES, PDO::PARAM_INT);
        $st->execute();
    }

    private static function checkPurpose(string $purpose): void
    {
        if (!in_array($purpose, self::PURPOSES, true)) {
            throw new \InvalidArgumentException('Unknown code purpose: ' . $purpose);
        }
    }
}
