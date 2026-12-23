<?php

declare(strict_types=1);

namespace Tokenlore\Http;

use Closure;

// Core of the server: request → router → response, plus security headers on every response
// (like securityHeaders in internal/httpapi/middleware.go) and error handling without details to the outside.
final class Kernel
{
    // Base CSP like web.BaseCSP in the Go server: no unsafe-inline; HTML responses only extend script-src with hashes.
    public const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'; form-action 'self'";

    private const SECURITY_HEADERS = [
        'Content-Security-Policy' => self::CSP,
        'Strict-Transport-Security' => 'max-age=31536000',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
        'Cross-Origin-Opener-Policy' => 'same-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
    ];

    private readonly Router $router;
    private readonly Closure $log;
    private ?Closure $routes;

    /**
     * @param (callable(Router, Request): void)|null $routes registers the routes; runs once per request
     *        before dispatching (the database, sessions etc. are wired there, see app/routes.php)
     * @param (callable(string): void)|null $log target for error messages (default: error_log)
     */
    public function __construct(?callable $routes = null, ?callable $log = null)
    {
        $this->routes = $routes === null ? null : Closure::fromCallable($routes);
        $this->log = $log === null ? static function (string $m): void {
            error_log($m);
        } : Closure::fromCallable($log);
        $this->router = new Router();
        // Without a database and sessions: only says that PHP and the core are running.
        $this->router->add('GET', '/healthz', static fn(): Response => Response::text(200, 'ok'));
    }

    public function router(): Router
    {
        return $this->router;
    }

    public function handle(Request $request): Response
    {
        try {
            if ($this->routes !== null) {
                $routes = $this->routes;
                $this->routes = null;
                $routes($this->router, $request);
            }
            $response = $this->router->dispatch($request);
        } catch (\Throwable $e) {
            // No details to the outside (paths, SQL); the cause is in the error log.
            ($this->log)(sprintf('%s: %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
            $response = str_starts_with($request->path, '/api/')
                ? ErrorCode::response(500, 'internal_error')
                : ErrorCode::text($request, 500, 'internal_error');
        }
        return $this->withSecurityHeaders($request, $response);
    }

    /** Sets the headers, insofar as the handler has not set them itself (the website extends the CSP). */
    private function withSecurityHeaders(Request $request, Response $response): Response
    {
        $headers = self::SECURITY_HEADERS;
        if (str_starts_with($request->path, '/api/')) {
            $headers['Cache-Control'] = 'no-store';
        }
        foreach ($headers as $name => $value) {
            if ($response->header($name) === null) {
                $response = $response->withHeader($name, $value);
            }
        }
        return $response;
    }
}
