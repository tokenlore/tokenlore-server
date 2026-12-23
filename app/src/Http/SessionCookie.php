<?php

declare(strict_types=1);

namespace Tokenlore\Http;

// Name and value of the session cookie. The name is __Host-tl_ plus the first 8 hex characters of
// sha256(scriptBase): __Host- enforces Path=/ without domain, the name separates two installations on
// the same host. If the name occurs several times in the request (say a slipped-in cookie),
// it counts as not logged in.
final class SessionCookie
{
    public static function name(Request $r): string
    {
        return '__Host-tl_' . substr(hash('sha256', $r->scriptBase), 0, 8);
    }

    /** Value of the session cookie; null if it is missing or occurs several times. The caller checks the format. */
    public static function token(Request $r): ?string
    {
        $name = self::name($r);
        $found = null;
        // Raw from the header: Request::cookies keeps only the first one for a duplicate name.
        foreach (explode(';', $r->header('cookie') ?? '') as $part) {
            $eq = strpos($part, '=');
            if ($eq === false || trim(substr($part, 0, $eq)) !== $name) {
                continue;
            }
            if ($found !== null) {
                return null;
            }
            $value = trim(substr($part, $eq + 1));
            if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
                $value = substr($value, 1, -1);
            }
            $found = $value;
        }
        return $found;
    }

    /** Sets the cookie for $maxAge seconds (0 deletes it). */
    public static function set(Response $response, Request $r, string $token, int $maxAge): Response
    {
        return $response->withCookie(self::name($r), $token, [
            'path' => '/', 'maxAge' => $maxAge, 'secure' => true, 'httpOnly' => true, 'sameSite' => 'Strict',
        ]);
    }
}
