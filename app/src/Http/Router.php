<?php

declare(strict_types=1);

namespace Tokenlore\Http;

// Dispatches requests by method and path pattern ({id} stands for exactly one path segment).
// A handler is callable(Request, array<string,string> $params): Response.
final class Router
{
    /** @var list<array{string, list<string|array{string}>, callable}> method, segments (text or [parameter name]), handler */
    private array $routes = [];
    /** @var callable|null */
    private $fallback = null;
    /** @var callable|null */
    private $apiFallback = null;

    public function add(string $method, string $pattern, callable $handler): void
    {
        if ($method !== strtoupper($method) || $pattern === '' || $pattern[0] !== '/') {
            throw new \InvalidArgumentException('Invalid route');
        }
        // Segment by segment like the Mux of the Go server: a {name} is a whole segment. Compared are the individually
        // decoded segments of the request (Request::segments()), so that %2F stays inside a segment and does not become a
        // separator (/api/admin/users/1%2Fdisable is not /api/admin/users/1/disable).
        $segments = [];
        foreach (explode('/', substr($pattern, 1)) as $part) {
            if (preg_match('/^\{([A-Za-z_][A-Za-z0-9_]*)\}\z/', $part, $m) === 1) {
                $segments[] = [$m[1]];
            } elseif (str_contains($part, '{')) {
                throw new \InvalidArgumentException('Invalid route');
            } else {
                $segments[] = $part;
            }
        }
        $this->routes[] = [$method, $segments === [''] ? [] : $segments, $handler];
    }

    /**
     * If the path matches the pattern, the parameters come out, otherwise null.
     *
     * @param list<string|array{string}> $pattern
     * @param list<string> $segments
     * @return array<string,string>|null
     */
    private static function match(array $pattern, array $segments): ?array
    {
        if (count($pattern) !== count($segments)) {
            return null;
        }
        $params = [];
        foreach ($pattern as $i => $part) {
            if (is_array($part)) {
                if ($segments[$i] === '') {
                    return null;
                }
                $params[$part[0]] = $segments[$i];
            } elseif ($part !== $segments[$i]) {
                return null;
            }
        }
        return $params;
    }

    /** Handler for all paths outside /api/ that match no route (e.g. the website). */
    public function fallback(callable $handler): void
    {
        $this->fallback = $handler;
    }

    /** Handler for paths under /api/ without a matching route (e.g. 503, as long as the setup is missing). */
    public function apiFallback(callable $handler): void
    {
        $this->apiFallback = $handler;
    }

    public function dispatch(Request $request): Response
    {
        $allowed = [];
        $segments = $request->segments();
        foreach ($this->routes as [$method, $pattern, $handler]) {
            $params = self::match($pattern, $segments);
            if ($params === null) {
                continue;
            }
            if ($method === $request->method || ($method === 'GET' && $request->method === 'HEAD')) {
                return $handler($request, $params);
            }
            $allowed[$method] = true;
        }
        $api = str_starts_with($request->path, '/api/');
        if ($allowed !== []) {
            $r = $api ? ErrorCode::response(405, 'method_not_allowed') : ErrorCode::text($request, 405, 'method_not_allowed');
            return $r->withHeader('Allow', implode(', ', array_keys($allowed)));
        }
        if (!$api && $this->fallback !== null) {
            return ($this->fallback)($request, []);
        }
        if ($api && $this->apiFallback !== null) {
            return ($this->apiFallback)($request, []);
        }
        return $api ? ErrorCode::response(404, 'not_found') : ErrorCode::text($request, 404, 'not_found');
    }
}
