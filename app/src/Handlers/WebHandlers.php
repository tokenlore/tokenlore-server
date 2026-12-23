<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Tokenlore\Http\BasePath;
use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\PageText;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;
use Tokenlore\Web\SpaPage;

// The website as the fallback for all paths outside /api/ (and outside the registered routes like /healthz):
// start page, static files via index.php/… and redirects of old page addresses to the hash route.
final class WebHandlers
{
    /** First path segments of the pages whose last segment is a name or an ID (web/src/routes/…/[id]). */
    private const NAMED_ROUTES = ['models', 'accounts', 'devices'];

    /**
     * Registers the fallback. $installDir is the installation directory with index.html, _app/, favicon.svg and
     * theme-init.js (the contents of web/build/ lie there next to index.php). $publicUrl is the stored
     * server address: if it ends on /index.php (the rewrite rules do not work), the page only runs via
     * index.php, otherwise its API calls (…/api/…) would lead nowhere.
     */
    public static function register(Router $router, string $installDir, ?string $publicUrl = null): void
    {
        $router->fallback(static fn(Request $r): Response => self::handle($r, $installDir, $publicUrl));
    }

    public static function handle(Request $r, string $installDir, ?string $publicUrl = null): Response
    {
        if ($r->method !== 'GET' && $r->method !== 'HEAD') {
            return ErrorCode::text($r, 405, 'method_not_allowed')->withHeader('Allow', 'GET, HEAD');
        }
        // The path of the request is decoded and without a slash at the end of /sub; for redirects what counts is
        // the address as it arrived.
        [$rawPath, $query] = BasePath::splitUri($r->rawUri);
        $name = substr($r->path, 1);
        $onlyIndexPhp = $publicUrl !== null && str_ends_with($publicUrl, '/index.php');

        if ($name === '' || $name === 'index.html') {
            // The CSS of the setup: its completion page loads it when the account already exists.
            if ($name === '' && ($r->query['asset'] ?? null) === SetupHandlers::CSS_ASSET) {
                return SetupHandlers::stylesheet();
            }
            if ($onlyIndexPhp && !$r->viaIndexPhp) {
                return self::redirect(302, BasePath::startFrom($r, true) . ($query === '' ? '' : '?' . $query));
            }
            // Start page of a subdirectory without a slash at the end (/sub): relative paths would resolve incorrectly.
            if ($name === '' && $r->scriptBase !== '' && !$r->viaIndexPhp && rawurldecode($rawPath) === $r->scriptBase) {
                return self::redirect(301, BasePath::start($r) . ($query === '' ? '' : '?' . $query));
            }
            return PageText::renewChoice($r, SpaPage::revalidate($r, SpaPage::render($installDir)), $r->isHttps(false));
        }
        $asset = SpaPage::asset($installDir, $name);
        if ($asset !== null) {
            return SpaPage::revalidate($r, $asset);
        }
        // Missing files under _app/ stay 404, otherwise the page would come back instead of a script.
        if ($name === '_app' || str_starts_with($name, '_app/')) {
            return ErrorCode::text($r, 404, 'not_found');
        }
        // A missing file (/favicon.ico, /robots.txt, /.env) is 404, not the website: otherwise every
        // search for files would get a redirect.
        if (self::looksLikeFile($r)) {
            return ErrorCode::text($r, 404, 'not_found');
        }
        // Old page address (/models, /devices/3): the route is now in the fragment of the start page,
        // the query belongs to the route ("#/models?range=7d").
        $start = BasePath::startFrom($r, $r->viaIndexPhp || $onlyIndexPhp);
        return self::redirect(302, $start . '#' . self::route($r) . ($query === '' ? '' : '?' . $query));
    }

    /**
     * Does the path look like a file? That is a dot in the last (non-empty) segment (/favicon.ico) or a
     * segment that starts with a dot (/.git/config, /.well-known/…). Excluded are the addresses of the pages
     * with a free name as the last segment (/models/gpt-4.1, /accounts/a.b, /devices/…): model names and
     * account IDs may contain dots (Limits::MODEL_PATTERN and ID_PATTERN), and their old addresses should
     * keep leading to the hash route.
     */
    private static function looksLikeFile(Request $r): bool
    {
        $segments = $r->segments();
        while ($segments !== [] && end($segments) === '') {
            array_pop($segments);
        }
        if ($segments === []) {
            return false;
        }
        // Even for the named pages, a hidden last segment (/models/.env) is not an address of a page.
        if (count($segments) >= 2 && in_array($segments[0], self::NAMED_ROUTES, true)) {
            return end($segments)[0] === '.';
        }
        foreach ($segments as $segment) {
            if ($segment !== '' && $segment[0] === '.') {
                return true;
            }
        }
        return str_contains(end($segments), '.');
    }

    private static function redirect(int $status, string $location): Response
    {
        return (new Response($status))->withHeader('Location', $location);
    }

    /**
     * The route for the fragment: the path behind the installation path (and behind index.php), split
     * segment by segment on the raw path. So %2F stays inside the segment ("a%2Fb") instead of becoming a separator. Each
     * segment is re-encoded so that nothing unencoded (control characters, spaces) comes into the header.
     * A slash at the end is dropped.
     */
    private static function route(Request $r): string
    {
        // Without a raw address (or with a differing spelling of the installation path): decoded path.
        $rest = BasePath::tail($r) ?? array_slice(explode('/', $r->path), 1);
        while ($rest !== [] && end($rest) === '') {
            array_pop($rest);
        }
        return '/' . implode('/', array_map(static fn(string $s): string => rawurlencode(rawurldecode($s)), $rest));
    }
}
