<?php

declare(strict_types=1);

namespace Tokenlore\Config;

use PDO;
use Tokenlore\Db\Database;

// Server-wide settings from the table server_settings (only admins change them):
// public_url (public address), trust_proxy ('0' | '1') and ca_pem (the operator's own CA certificate for --ca); plus the
// immutable server_id (read-only). The keys mail_verified and mail_error in the same table are managed by
// Mail\Mailer; save() does not know them.
// An instance reads the table once when loading and updates itself on save().
final class ServerSettings
{
    /** Upper bound for the uploaded certificate (like maxCAFile in cafp.go). */
    private const MAX_CA_BYTES = 64 * 1024;

    private const HOST = '(?:[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)*|\[[0-9A-Fa-f:.]+\])';

    /** @param array<string,string> $values */
    private function __construct(private readonly Database $db, private array $values)
    {
    }

    public static function load(Database $db): self
    {
        $values = [];
        foreach ($db->pdo()->query('select key, value from server_settings') as $row) {
            $values[(string) $row['key']] = (string) $row['value'];
        }
        return new self($db, $values);
    }

    /** Stored public address without trailing slash; null: the address is detected from the request. */
    public function publicUrl(): ?string
    {
        $v = $this->values['public_url'] ?? '';
        return $v === '' ? null : $v;
    }

    /**
     * Identifier of this server (64 hex characters, lowercase). It is created when the database is created and is immutable:
     * save() does not know the key, database triggers forbid changing and deleting.
     */
    public function serverId(): string
    {
        $id = $this->values['server_id'] ?? '';
        if (preg_match('/^[0-9a-f]{64}\z/', $id) !== 1) {
            throw new \RuntimeException('server_id missing or invalid');
        }
        return $id;
    }

    public function trustProxy(): bool
    {
        return ($this->values['trust_proxy'] ?? '0') === '1';
    }

    /**
     * The uploaded CA certificate as PEM (only the re-encoded first CERTIFICATE block); null without
     * certificate or if the stored row is unusable (then the server returns nothing).
     */
    public function caPem(): ?string
    {
        $stored = $this->values['ca_pem'] ?? null;
        return $stored === null ? null : (self::parseCa($stored)['pem'] ?? null);
    }

    /** SHA-256 over the DER of the certificate as "AB:CD:…" (uppercase); empty without certificate. */
    public function caFingerprint(): string
    {
        $stored = $this->values['ca_pem'] ?? null;
        $ca = $stored === null ? null : self::parseCa($stored);
        return $ca === null ? '' : self::fingerprint($ca['der']);
    }

    /**
     * Saves the settings given in $changes (all or nothing). Keys:
     * public_url (string; empty or null removes), trust_proxy (bool), ca_pem (string; empty or null removes).
     * Invalid values throw a SettingError (code and field name), without changing anything.
     *
     * @param array<string,mixed> $changes
     */
    public function save(array $changes): void
    {
        /** @var array<string,string> $set */
        $set = [];
        /** @var list<string> $remove */
        $remove = [];
        foreach ($changes as $key => $value) {
            switch ($key) {
                case 'public_url':
                    $url = self::optionalString($value, 'public_url');
                    if ($url === null) {
                        $remove[] = $key;
                    } else {
                        $url = self::encodePath($url);
                        if (!self::validPublicUrl($url)) {
                            throw new SettingError('invalid_public_url', $key);
                        }
                        $set[$key] = rtrim($url, '/');
                    }
                    break;
                case 'trust_proxy':
                    if (!is_bool($value)) {
                        throw new SettingError('invalid_setting', $key);
                    }
                    $set[$key] = $value ? '1' : '0';
                    break;
                case 'ca_pem':
                    $pem = self::optionalString($value, 'ca_pem');
                    if ($pem === null) {
                        $remove[] = $key;
                    } else {
                        $ca = self::parseCa($pem);
                        if ($ca === null) {
                            throw new SettingError('invalid_certificate', $key);
                        }
                        $set[$key] = $ca['pem'];
                    }
                    break;
                default:
                    throw new SettingError('unknown_setting', (string) $key);
            }
        }
        $this->db->tx(static function (PDO $pdo) use ($set, $remove): void {
            $upsert = $pdo->prepare('insert into server_settings (key, value) values (?, ?) on conflict(key) do update set value = excluded.value');
            foreach ($set as $key => $value) {
                $upsert->execute([$key, $value]);
            }
            $delete = $pdo->prepare('delete from server_settings where key = ?');
            foreach ($remove as $key) {
                $delete->execute([$key]);
            }
        });
        foreach ($set as $key => $value) {
            $this->values[$key] = $value;
        }
        foreach ($remove as $key) {
            unset($this->values[$key]);
        }
    }

    /**
     * Checks the public address: https, host (name or IP, optional port), path allowed (without . and ..),
     * no user part, no query, no fragment, no space, control, format or backslash characters. The path may contain spaces
     * and characters beyond ASCII, but only percent-encoded like in the browser (uppercase hex digits, valid UTF-8); see
     * validEncodedSegment. Any other percent sign is invalid, so nothing can hide a slash, a dot or a second encoding.
     */
    public static function validPublicUrl(string $url): bool
    {
        if (preg_match('/[\s\p{Cc}\p{Cf}\\\\?#]/u', $url) !== 0) {
            return false;
        }
        if (!preg_match('#^https://(' . self::HOST . ')(?::([0-9]{1,5}))?((?:/(?:[A-Za-z0-9._~-]|%20|%[89A-F][0-9A-F])+)*/?)\z#', $url, $m)) {
            return false;
        }
        if ($m[1][0] === '[' && filter_var(substr($m[1], 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }
        if (($m[2] ?? '') !== '' && ((int) $m[2] < 1 || (int) $m[2] > 65535)) {
            return false;
        }
        foreach (explode('/', $m[3] ?? '') as $segment) {
            if ($segment === '.' || $segment === '..' || (str_contains($segment, '%') && !self::validEncodedSegment($segment))) {
                return false;
            }
        }
        return true;
    }

    /**
     * A path segment with percent-encoded characters: decoded it must be valid UTF-8 without characters nobody sees in an
     * address (control, format, unassigned, separators other than the space, fillers and variation selectors), and must
     * not start or end with a space, which is a slip when copying rather than the name of a folder.
     */
    private static function validEncodedSegment(string $segment): bool
    {
        $name = rawurldecode($segment);
        return trim($name, ' ') === $name && preg_match(
            '/^(?:(?![\p{C}\p{Z}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{E0100}-\x{E01EF}]).| )+\z/u',
            $name,
        ) === 1;
    }

    /**
     * Brings the path of a typed address into the form of the browser: spaces and characters beyond ASCII percent-encoded,
     * hex digits uppercase. Everything else stays as it is; validPublicUrl decides about it.
     */
    private static function encodePath(string $url): string
    {
        if (preg_match('#^(https://[^/]*)(/.*)\z#s', $url, $m) !== 1) {
            return $url;
        }
        return $m[1] . preg_replace_callback(
            '/%[0-9A-Fa-f]{2}|[ \x80-\xFF]/',
            static fn(array $c): string => $c[0][0] === '%' ? strtoupper($c[0]) : rawurlencode($c[0]),
            $m[2],
        );
    }

    /** Empty or null: null (remove); otherwise the trimmed text. Other types are invalid. */
    private static function optionalString(mixed $value, string $key): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value)) {
            throw new SettingError('invalid_setting', $key);
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    /**
     * Reads the first CERTIFICATE block (like readCACert in cafp.go): other blocks, such as a
     * key accidentally included, are skipped and never returned; header lines in the block
     * are dropped. If the first CERTIFICATE block is not a valid X.509 certificate, everything counts as invalid.
     *
     * @return array{pem:string, der:string}|null PEM re-encoded (64 characters per line)
     */
    private static function parseCa(string $pem): ?array
    {
        if (strlen($pem) > self::MAX_CA_BYTES) {
            return null;
        }
        if (preg_match_all('/-----BEGIN ([A-Z0-9 ]+)-----\r?\n(.*?)\r?\n?-----END \1-----/s', $pem, $blocks, PREG_SET_ORDER) < 1) {
            return null;
        }
        foreach ($blocks as [, $type, $body]) {
            if ($type !== 'CERTIFICATE') {
                continue;
            }
            $der = self::decodeBody($body);
            if ($der === null) {
                return null;
            }
            $out = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
            // openssl_x509_read reports an unusable certificate as a warning; here that is a normal case.
            set_error_handler(static fn(): bool => true);
            try {
                $cert = openssl_x509_read($out);
            } finally {
                restore_error_handler();
            }
            while (openssl_error_string() !== false) {
                // Empty the error queue so that later OpenSSL calls do not inherit it.
            }
            return $cert === false ? null : ['pem' => $out, 'der' => $der];
        }
        return null;
    }

    private static function decodeBody(string $body): ?string
    {
        $lines = preg_split('/\r?\n/', trim($body)) ?: [];
        $i = 0;
        while ($i < count($lines) && str_contains($lines[$i], ':')) {
            $i++;
        }
        if ($i > 0 && ($lines[$i] ?? null) === '') {
            $i++;
        }
        $b64 = preg_replace('/\s+/', '', implode('', array_slice($lines, $i))) ?? '';
        $der = base64_decode($b64, true);
        return $der === false || $der === '' ? null : $der;
    }

    private static function fingerprint(string $der): string
    {
        return strtoupper(implode(':', str_split(hash('sha256', $der), 2)));
    }
}
