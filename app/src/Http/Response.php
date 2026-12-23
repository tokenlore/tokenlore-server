<?php

declare(strict_types=1);

namespace Tokenlore\Http;

use Tokenlore\Util\GoJson;

// Response of the server. Immutable: with*() returns a copy.
//
// The content is in memory ($body in the constructor) or in a file ($file), which send() outputs with readfile()
// without loading it entirely (large files of the website). In both cases it is read as $r->body;
// a file is not read until this access (only tests and callers that need the text do that).
//
// Work after the response (withAfter, such as sending a code mail) is run by Http\AfterResponse once the
// response has reached the browser; send() alone does not run it.
//
// @property-read string $body
final class Response
{
    // \z instead of $: a newline at the end must not slip through.
    private const TOKEN = '/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+\z/';
    private const COOKIE_VALUE = '/^[\x21\x23-\x2B\x2D-\x3A\x3C-\x5B\x5D-\x7E]*\z/';
    private const COOKIE_PATH = '/^\/[\x21\x23-\x3A\x3C-\x7E]*\z/';

    /** @var array<string, array{string, string}> lowercased name => [name, value] */
    private array $headers = [];
    /** @var list<string> */
    private array $cookies = [];
    /** @var list<\Closure(): void> */
    private array $after = [];

    private readonly string $text;

    /** @param string|null $file path of the file that is output instead of $body (the caller checks it first) */
    public function __construct(public readonly int $status = 200, string $body = '', private readonly ?string $file = null)
    {
        $this->text = $body;
    }

    public function __get(string $name): string
    {
        if ($name !== 'body') {
            throw new \Error('Undefined property: ' . self::class . '::$' . $name);
        }
        if ($this->file === null) {
            return $this->text;
        }
        $content = @file_get_contents($this->file);
        return $content === false ? '' : $content;
    }

    public function __isset(string $name): bool
    {
        return $name === 'body';
    }

    /** JSON response in Go's style (umlauts and slashes readable, < > & escaped, numbers like Go): see GoJson. */
    public static function json(int $status, mixed $data): self
    {
        return (new self($status, GoJson::encode($data) . "\n"))->withHeader('Content-Type', 'application/json');
    }

    /** Error response `{"error": msg}`. */
    public static function error(int $status, string $msg): self
    {
        return self::json($status, ['error' => $msg]);
    }

    public static function text(int $status, string $body): self
    {
        return (new self($status, $body))->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    /** Response without content (default 204). */
    public static function empty(int $status = 204): self
    {
        return new self($status);
    }

    /** Sets the header (replaces one with the same name). Newlines and invalid names are rejected. */
    public function withHeader(string $name, string $value): self
    {
        if (!preg_match(self::TOKEN, $name) || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value)) {
            throw new \InvalidArgumentException('Invalid header');
        }
        $c = clone $this;
        $c->headers[strtolower($name)] = [$name, $value];
        return $c;
    }

    /**
     * Adds a Set-Cookie. Options: path ('/'), maxAge (without: session cookie; 0 deletes),
     * secure (true), httpOnly (true), sameSite ('Strict'; also 'Lax' or 'None').
     *
     * @param array{path?:string,maxAge?:int,secure?:bool,httpOnly?:bool,sameSite?:string} $opts
     */
    public function withCookie(string $name, string $value, array $opts = []): self
    {
        $path = $opts['path'] ?? '/';
        $sameSite = $opts['sameSite'] ?? 'Strict';
        if (!preg_match(self::TOKEN, $name) || !preg_match(self::COOKIE_VALUE, $value)
            || !preg_match(self::COOKIE_PATH, $path)
            || !in_array($sameSite, ['Strict', 'Lax', 'None'], true)) {
            throw new \InvalidArgumentException('Invalid cookie');
        }
        $line = $name . '=' . $value . '; Path=' . $path;
        if (isset($opts['maxAge'])) {
            $line .= '; Max-Age=' . $opts['maxAge'];
        }
        if ($opts['secure'] ?? true) {
            $line .= '; Secure';
        }
        if ($opts['httpOnly'] ?? true) {
            $line .= '; HttpOnly';
        }
        $c = clone $this;
        $c->cookies[] = $line . '; SameSite=' . $sameSite;
        return $c;
    }

    /**
     * Attaches work that only runs after the response is sent (Http\AfterResponse). The response itself must not
     * reveal anything about it: whoever wants to answer equally fast whether work follows or not also attaches an empty one. It
     * needs content: under Apache with mod_php a 204 arrives only after the work (Http\AfterResponse).
     *
     * @param \Closure(): void $job
     */
    public function withAfter(\Closure $job): self
    {
        $c = clone $this;
        $c->after[] = $job;
        return $c;
    }

    /** @return list<\Closure(): void> the work after the response, in the order of withAfter */
    public function afterJobs(): array
    {
        return $this->after;
    }

    /** Value of a header (name is case-insensitive) or null. */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][1] ?? null;
    }

    /** @return array<string,string> name => value, as sent */
    public function headerLines(): array
    {
        $out = [];
        foreach ($this->headers as [$name, $value]) {
            $out[$name] = $value;
        }
        return $out;
    }

    /** @return list<string> Set-Cookie values */
    public function cookieLines(): array
    {
        return $this->cookies;
    }

    /** Outputs status, headers, cookies and (except for HEAD: $withBody = false) the content. */
    public function send(bool $withBody = true): void
    {
        http_response_code($this->status);
        foreach ($this->headerLines() as $name => $value) {
            header($name . ': ' . $value);
        }
        foreach ($this->cookies as $cookie) {
            header('Set-Cookie: ' . $cookie, false);
        }
        if ($withBody) {
            $this->writeBody();
        }
    }

    /** Outputs the content; a file piece by piece (readfile), not entirely in memory. */
    public function writeBody(): void
    {
        if ($this->file !== null) {
            @readfile($this->file);
            return;
        }
        echo $this->text;
    }
}
