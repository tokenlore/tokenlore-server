<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Closure;
use Tokenlore\Auth\AuthError;
use Tokenlore\Auth\Users;
use Tokenlore\Config\BaseUrl;
use Tokenlore\Config\Paths;
use Tokenlore\Config\ServerSettings;
use Tokenlore\Http\BasePath;
use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\PageText;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;
use Tokenlore\Setup\Requirements;
use Tokenlore\Setup\SelfFetch;
use Tokenlore\Setup\Setup;
use Tokenlore\Setup\SetupClosed;

// The setup in the browser: a plain PHP page (app/templates/setup.php with setup.css, without script and
// without inline style, and therefore under the strict CSP), which also runs without a database. As long as Setup::needed()
// applies, it is the answer to every page request and the API answers 503; afterwards (an account exists)
// 404 – permanently.
//
// Flow: GET shows requirements, hints and form; POST (only on the start address) checks the token
// (double cookie: short-lived cookie tl_setup and an equal csrf field), the requirements, the data directory (accessible
// from outside: no completion), the proof file (Setup::PROOF_FILE with the code for this token) and the inputs, and calls
// Setup::run. The setup never reads the mail sending: the admin sets it up after the first login on the
// duty page "Set up sending mail" (Email\Duty). The completion shows the confirmation and checks the data directory once more from outside (with a disposable test file, never with the name of the database).
//
// Language: German or English per Http\PageText::lang (?lang, cookie tl_lang, Accept-Language); all texts are there.
final class SetupHandlers
{
    private const COOKIE = 'tl_setup';
    // Over https with __Host-: only this very address (secure, Path=/, without domain) may set it. A neighbouring subdomain
    // or an attacker on the network thus cannot slip the owner a token of their own whose proof code they know.
    private const HOST_COOKIE = '__Host-tl_setup';
    // Long enough to upload the proof file via FTP: its code is tied to the token of this cookie.
    private const COOKIE_TTL = 7200;
    private const MAX_BODY = 8192;
    /** index.php?asset=setup.css: the CSS of the page; WebHandlers delivers it after the setup too. */
    public const CSS_ASSET = 'setup.css';
    private const API_DEPTH = 6;

    // The setup of the request it was last built for (see setupFor).
    private ?Request $setupRequest = null;
    private ?Setup $setup = null;

    private function __construct(
        private readonly Paths $paths,
        private readonly ?Closure $fetch,
        private readonly ?Closure $env,
    ) {
    }

    /**
     * Registers the setup: the fallback for all pages outside /api/ and placeholders for /api/…
     * (up to six path segments, all common methods), which answer 503. Before every response it checks again,
     * whether the setup is still needed (otherwise 404). The caller (app/routes.php) registers it only as long as
     * Setup::needed($paths) applies, and leaves everything else out then.
     *
     * @param (callable(string): ?array{status:int, head:string})|null $fetch fetcher for the self-checks
     *        (default: SelfFetch::forRequest, so the server's own address); a fake in tests
     * @param (callable(string): mixed)|null $env check function for Requirements::check (tests only)
     */
    public static function register(Router $router, Paths $paths, ?callable $fetch = null, ?callable $env = null): void
    {
        $h = new self($paths, $fetch === null ? null : Closure::fromCallable($fetch), $env === null ? null : Closure::fromCallable($env));
        $router->fallback($h->page(...));
        for ($depth = 1; $depth <= self::API_DEPTH; $depth++) {
            $pattern = '/api/' . implode('/', array_map(static fn(int $i): string => '{s' . $i . '}', range(1, $depth)));
            foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                $router->add($method, $pattern, $h->api(...));
            }
        }
    }

    // Built once per request (submit calls form on errors, both need it): the fetcher connects to the server's own
    // address from this request (SERVER_ADDR/SERVER_PORT). The request itself serves as the key, so that a handler
    // serving several requests (tests) never picks up the setup of another one.
    private function setupFor(Request $r): Setup
    {
        if ($this->setupRequest !== $r || $this->setup === null) {
            $this->setupRequest = $r;
            $this->setup = new Setup($this->paths, $this->fetch ?? SelfFetch::forRequest($r));
        }
        return $this->setup;
    }

    private function api(Request $r): Response
    {
        if (!Setup::needed($this->paths)) {
            return ErrorCode::response(404, 'not_found');
        }
        if ($r->path === '/api/healthz') {
            // For the self-fetch (Setup::authorizationArrives): only whether an Authorization header arrived, never its content.
            return Response::json(503, ['error' => Setup::NOT_READY, 'code' => 'setup_incomplete', 'authorization' => $r->header('authorization') !== null]);
        }
        return ErrorCode::response(503, 'setup_incomplete');
    }

    private function page(Request $r): Response
    {
        if (!Setup::needed($this->paths)) {
            return ErrorCode::text($r, 404, 'not_found');
        }
        if ($r->method === 'GET' || $r->method === 'HEAD') {
            if (($r->query['asset'] ?? null) === self::CSS_ASSET) {
                return self::stylesheet();
            }
            if ($r->method === 'HEAD') {
                // Headers as for GET, but without checks and fetches.
                return self::finish($r, (new Response(200))->withHeader('Content-Type', 'text/html; charset=utf-8')->withHeader('Cache-Control', 'no-store'));
            }
            return $this->form($r, 200, [], '');
        }
        if ($r->method === 'POST') {
            return $r->path === '/' ? $this->submit($r) : ErrorCode::text($r, 404, 'not_found');
        }
        return ErrorCode::text($r, 405, 'method_not_allowed')->withHeader('Allow', 'GET, HEAD, POST');
    }

    /** The CSS of the setup page (static and harmless, therefore also accessible after the setup). */
    public static function stylesheet(): Response
    {
        $css = file_get_contents(self::templateDir() . '/setup.css');
        if ($css === false) {
            throw new \RuntimeException('setup.css missing in app/templates');
        }
        return (new Response(200, $css))
            ->withHeader('Content-Type', 'text/css; charset=utf-8')
            ->withHeader('Cache-Control', 'no-cache');
    }

    private function submit(Request $r): Response
    {
        $type = strtolower(trim(explode(';', $r->header('content-type') ?? '', 2)[0]));
        if ($type !== 'application/x-www-form-urlencoded') {
            return ErrorCode::text($r, 415, 'unsupported_media_type');
        }
        if (strlen($r->body) > self::MAX_BODY) {
            return ErrorCode::text($r, 413, 'request_too_large');
        }
        parse_str($r->body, $fields);
        $text = static fn(string $name): ?string => isset($fields[$name]) && is_string($fields[$name]) ? $fields[$name] : null;

        $lang = PageText::lang($r);
        $err = static fn(string $key, array $vars = []): array => [PageText::get($lang, $key, $vars)];
        $cookie = $r->cookie(self::cookieName($r));
        $sent = $text('csrf');
        if ($cookie === null || !self::validToken($cookie) || $sent === null || !hash_equals($cookie, $sent)) {
            return $this->form($r, 403, $err('error.csrf'), '');
        }

        $username = trim($text('username') ?? '');
        $password = $text('password') ?? '';
        $trust = ($text('trust_proxy') ?? '') === '1';

        $ctx = $this->context($r);
        if (Requirements::blocking($ctx['checks'])) {
            return $this->form($r, 400, $err('error.blocking'), $username);
        }
        $setup = $this->setupFor($r);
        // If the data directory is accessible from outside, the setup stays closed: database and emergency code would be exposed there.
        if ($setup->dataFolderExposure(self::cleanBase($r, $trust)) === Setup::EXPOSED) {
            return $this->form($r, 400, $err('error.exposed'), $username);
        }
        if (!$setup->proofPresent($cookie)) {
            return $this->form($r, 400, $err('error.proof', ['file' => Setup::PROOF_FILE]), $username);
        }
        if ($password !== ($text('password2') ?? '')) {
            return $this->form($r, 400, $err('error.passwordMismatch'), $username);
        }
        try {
            Users::checkLength($password);
        } catch (AuthError $e) {
            return $this->form($r, 400, [self::authMessage($lang, $e)], $username);
        }

        // Address for the plugins: detected (with the proxy choice of the form); if the rewrite rules do not work,
        // with /index.php, otherwise all addresses would lead nowhere.
        $detected = BaseUrl::detect($r, $trust);
        $rewrite = $setup->rewriteWorks(self::cleanBase($r, $trust));
        $store = $rewrite === false && !$r->viaIndexPhp ? $detected . '/index.php' : $detected;

        try {
            $setup->run($username, $password, $store, $trust);
        } catch (SetupClosed) {
            return ErrorCode::text($r, 404, 'not_found');
        } catch (AuthError $e) {
            return $this->form($r, 400, [self::authMessage($lang, $e)], $username);
        }

        $exposure = $setup->dataFolderExposure(self::cleanBase($r, $trust));
        $html = self::render([
            'done' => true,
            'username' => $username,
            'storedUrl' => ServerSettings::validPublicUrl($store) ? rtrim($store, '/') : null,
            'exposure' => $exposure,
            'dataPath' => $setup->dataUrlPath(),
            'base' => self::cleanBase($r, $trust),
            'scriptBase' => $r->scriptBase,
            'rewrite' => $rewrite,
            // Without rewrite rules the page only runs via index.php (its API calls attach to it).
            'next' => $rewrite === false ? BasePath::of($r) . '/index.php' : self::actionUrl($r),
            'css' => self::cssUrl($r),
            'lang' => $lang,
        ]);
        return self::finish($r, self::html(200, $html)->withCookie(self::cookieName($r), '', $this->cookieOptions($r, 0)));
    }

    /** The page with requirements, hints and form (status 200, on errors 400 or 403). */
    private function form(Request $r, int $status, array $errors, string $username): Response
    {
        $ctx = $this->context($r);
        $blocking = Requirements::blocking($ctx['checks']);
        $base = self::cleanBase($r, $ctx['proxy']);
        // Fetches only if the server can run at all; otherwise there is nothing to check.
        // A self-fetch of its own that lands here does not check again (otherwise the server would call
        // itself endlessly, for example if it also passes requests for the test file to index.php).
        $setup = $this->setupFor($r);
        $exposure = Setup::UNKNOWN;
        $rewrite = null;
        $authorization = null;
        if (!$blocking && $r->header('user-agent') !== SelfFetch::USER_AGENT) {
            $exposure = $setup->dataFolderExposure($base);
            $rewrite = $setup->rewriteWorks($base);
            $authorization = $setup->authorizationArrives($base, $rewrite);
        }
        $token = $r->cookie(self::cookieName($r));
        if ($token === null || !self::validToken($token)) {
            $token = bin2hex(random_bytes(32));
        }
        $detected = BaseUrl::detect($r, $ctx['proxy']);
        $proofPresent = !$blocking && $setup->proofPresent($token);
        $html = self::render([
            'done' => false,
            'checks' => $ctx['checks'],
            'critical' => Requirements::CRITICAL,
            'blocking' => $blocking,
            'https' => $ctx['https'],
            'proxySuggested' => $ctx['proxy'],
            'exposure' => $exposure,
            'rewrite' => $rewrite,
            'authorization' => $authorization,
            'dataPath' => $setup->dataUrlPath(),
            'base' => $base,
            'scriptBase' => $r->scriptBase,
            'storedUrl' => $rewrite === false && !$r->viaIndexPhp ? $detected . '/index.php' : $detected,
            'action' => self::actionUrl($r),
            'css' => self::cssUrl($r),
            'csrf' => $token,
            'proofFile' => Setup::PROOF_FILE,
            'proofCode' => Setup::proofCode($token),
            'proofPresent' => $proofPresent,
            'errors' => $errors,
            'username' => $username,
            'lang' => PageText::lang($r),
        ]);
        return self::finish($r, self::html($status, $html)->withCookie(self::cookieName($r), $token, $this->cookieOptions($r, self::COOKIE_TTL)));
    }

    /** @return array{checks: list<array{name:string, label:string, ok:bool, hint:string}>, proxy: bool, https: bool} */
    private function context(Request $r): array
    {
        $proxy = Setup::proxySuggested($r);
        $https = $r->isHttps($proxy);
        $lang = PageText::lang($r);
        $checks = Requirements::check($this->paths, $https, $this->env, $lang);
        return ['checks' => $checks, 'proxy' => $proxy, 'https' => $https];
    }

    /** @return array{path:string,maxAge:int,secure:bool,httpOnly:bool,sameSite:string} */
    private function cookieOptions(Request $r, int $maxAge): array
    {
        // Secure only if the visitor uses https: a Secure cookie would never arrive over http. __Host- requires Path=/.
        $https = $r->isHttps(Setup::proxySuggested($r));
        return [
            'path' => $https ? '/' : PageText::cookiePath($r),
            'maxAge' => $maxAge,
            'secure' => $https,
            'httpOnly' => true,
            // Lax instead of Strict: when the owner comes back via a link (hoster panel, mail), their token stays
            // and with it the code of the proof file. Forms on other sites (POST) do not get the cookie even with Lax.
            'sameSite' => 'Lax',
        ];
    }

    // Language: Vary and, for ?lang, the cookie of the choice (PageText::finish); Secure as for the form cookie.
    private static function finish(Request $r, Response $response): Response
    {
        return PageText::finish($r, $response, $r->isHttps(Setup::proxySuggested($r)));
    }

    /** Text for an AuthError in the language of the page (error.auth.<reason>, otherwise a general one). */
    private static function authMessage(string $lang, AuthError $e): string
    {
        $key = 'error.auth.' . $e->reason;
        return PageText::has($lang, $key)
            ? PageText::get($lang, $key, ['min' => Users::MIN_PASSWORD_LEN])
            : PageText::get($lang, 'error.auth.other');
    }

    private static function cookieName(Request $r): string
    {
        return $r->isHttps(Setup::proxySuggested($r)) ? self::HOST_COOKIE : self::COOKIE;
    }

    /** Address of the application without /index.php: there the rewrite rules work (or are missing). */
    private static function cleanBase(Request $r, bool $trustProxy): string
    {
        $base = BaseUrl::detect($r, $trustProxy);
        return $r->viaIndexPhp ? substr($base, 0, -strlen('/index.php')) : $base;
    }

    /** Start address the form goes to: the same one the page came over (index.php only if it was necessary). */
    private static function actionUrl(Request $r): string
    {
        $lang = $r->query['lang'] ?? null;
        // Pass along the chosen language, so that the response to the form keeps it even without the cookie.
        $query = $lang === 'de' || $lang === 'en' ? '?lang=' . $lang : '';
        return BasePath::start($r) . $query;
    }

    // Always via index.php?…: the query works on every server, without rewriting and without PATH_INFO.
    private static function cssUrl(Request $r): string
    {
        return BasePath::of($r) . '/index.php?asset=' . self::CSS_ASSET;
    }

    private static function validToken(string $token): bool
    {
        return preg_match('/^[0-9a-f]{64}\z/', $token) === 1;
    }

    private static function templateDir(): string
    {
        return dirname(__DIR__, 2) . '/templates';
    }

    private static function html(int $status, string $html): Response
    {
        return (new Response($status, $html))
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** @param array<string,mixed> $v */
    private static function render(array $v): string
    {
        // Its own scope: the template only sees $v.
        return (static function (array $v): string {
            ob_start();
            try {
                require self::templateDir() . '/setup.php';
                return (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        })($v);
    }
}
