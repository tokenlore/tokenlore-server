<?php

declare(strict_types=1);

namespace Tokenlore\Http;

use Closure;

// Sends the response and then runs the attached work (Response::withAfter), such as sending a
// code mail. So the response duration does not reveal whether a mail went out (success criterion 12: "Forgot your
// password?", and for the code for one's own address, whether it is taken).
//
// - With PHP-FPM (fastcgi_finish_request) or LiteSpeed (litespeed_finish_request): send the response, finish the request
//   at the webserver, then the work.
// - Without either: send the response uncompressed with Content-Length and Connection: close and flush it, then the work,
//   then wait until PAD_SECONDS have passed since sending. If the flushing does not reach the browser (buffer in the
//   webserver), it sees the response only after this waiting time, but equally late on every path. So that the work
//   does not exceed the waiting time, the server sends mails on this path with the limit MAIL_SECONDS
//   (app/routes.php).
//
// Three pitfalls on the second path, all measured under Apache with mod_php:
// - The response needs content: Apache holds back a 204 until the end of the PHP process.
// - If PHP or Apache compresses afterwards, Content-Length is wrong (truncated response) or missing (the browser
//   waits for the end); therefore plainOutput turns both off for this response.
// - The waiting time counts from sending, not from the start of the request: the sender determines that. If they sent the
//   body only after 4.5 s on purpose, the mail would have only 0.5 s left, and the duration would reveal whether one went out.
//
// Without attached work, emit() sends the response like Response::send.
final class AfterResponse
{
    /** Without finishing early (finisher): every request with work keeps running this long (seconds from sending the response). */
    public const PAD_SECONDS = 5.0;
    /** Without finishing early (finisher): limit for an SMTP send after the response, well below PAD_SECONDS. */
    public const MAIL_SECONDS = 4.0;
    /** Functions with which PHP finishes the request before the work: PHP-FPM, LiteSpeed (LSAPI). */
    public const FINISHERS = ['fastcgi_finish_request', 'litespeed_finish_request'];

    private readonly ?Closure $finishRequest;
    private readonly Closure $flush;
    private readonly Closure $now;
    private readonly Closure $sleep;
    private readonly Closure $log;
    private readonly ?Closure $plainOutput;

    /**
     * @param (callable(): mixed)|null $finishRequest finishes the request at the webserver (finisher());
     *        null: there is none
     * @param callable(): void $flush empties the output buffers to the browser
     * @param callable(): float $now seconds (microtime(true))
     * @param callable(float): void $sleep waits that many seconds
     * @param callable(string): void $log error log for work that ends with an exception
     * @param (callable(): bool)|null $plainOutput turns off all compression before sending (plainOutput());
     *        false: a buffer remains that can change the content. null: nothing to do
     */
    public function __construct(?callable $finishRequest, callable $flush, callable $now, callable $sleep, callable $log, ?callable $plainOutput = null)
    {
        $this->finishRequest = $finishRequest === null ? null : Closure::fromCallable($finishRequest);
        $this->flush = Closure::fromCallable($flush);
        $this->now = Closure::fromCallable($now);
        $this->sleep = Closure::fromCallable($sleep);
        $this->log = Closure::fromCallable($log);
        $this->plainOutput = $plainOutput === null ? null : Closure::fromCallable($plainOutput);
    }

    /** For index.php: the functions from PHP. */
    public static function forRuntime(): self
    {
        return new self(
            self::finisher(),
            static function (): void {
                while (ob_get_level() > 0 && @ob_end_flush()) {
                }
                flush();
            },
            static fn(): float => microtime(true),
            static function (float $seconds): void {
                usleep((int) round($seconds * 1_000_000));
            },
            static function (string $m): void {
                error_log($m);
            },
            self::plainOutput(...),
        );
    }

    /**
     * Makes sure that the response reaches the browser as it is sent. PHP compresses in an
     * output buffer (zlib.output_compression, ob_gzhandler): discard them all; ini_set is not enough if the host
     * enforces the setting. Apache (mod_deflate, mod_brotli) can be turned off from here only under mod_php.
     *
     * @return bool false if a buffer cannot be discarded
     */
    private static function plainOutput(): bool
    {
        if (function_exists('apache_setenv')) {
            apache_setenv('no-gzip', '1');
            apache_setenv('no-brotli', '1');
        }
        while (ob_get_level() > 0 && @ob_end_clean()) {
        }
        return ob_get_level() === 0;
    }

    /**
     * The only place that detects whether PHP can finish the request before the work: the name of the function for it
     * (FINISHERS, the first one present) or null. Mail sending asks here too (mail() only with finishing early,
     * Mail\MailFile).
     *
     * @param (callable(string): bool)|null $exists replacement for function_exists (tests)
     */
    public static function finisher(?callable $exists = null): ?string
    {
        foreach (self::FINISHERS as $name) {
            if ($exists === null ? function_exists($name) : $exists($name)) {
                return $name;
            }
        }
        return null;
    }

    /**
     * Can PHP finish the request before the work (PHP-FPM or LiteSpeed)?
     *
     * @param (callable(string): bool)|null $exists replacement for function_exists (tests)
     */
    public static function canFinishEarly(?callable $exists = null): bool
    {
        return self::finisher($exists) !== null;
    }

    /**
     * Sends $response (without content when $withBody = false, i.e. HEAD) and then runs its work.
     */
    public function emit(Response $response, bool $withBody): void
    {
        $jobs = $response->afterJobs();
        if ($jobs === []) {
            $response->send($withBody);
            return;
        }
        if ($this->finishRequest !== null) {
            $response->send($withBody);
            ($this->finishRequest)();
            $this->run($jobs);
            return;
        }
        // If the browser disconnects after the response, the work should still run to the end.
        ignore_user_abort(true);
        $plain = $this->plainOutput === null || ($this->plainOutput)();
        $sent = ($this->now)();
        // If a buffer still changes the content, better without a length: the response then arrives late but complete.
        ($plain ? self::closing($response) : $response)->send($withBody);
        ($this->flush)();
        $this->run($jobs);
        $wait = $sent + self::PAD_SECONDS - ($this->now)();
        if ($wait > 0) {
            ($this->sleep)($wait);
        }
    }

    /**
     * The response for the path without finishing early: with Content-Length and Connection: close the browser knows
     * that it is complete, even if PHP keeps working afterwards.
     */
    public static function closing(Response $response): Response
    {
        return $response->withHeader('Content-Length', (string) strlen($response->body))->withHeader('Connection', 'close');
    }

    /**
     * Runs the work; an exception ends up in the error log and does not hold up the rest of the work (the response is
     * already sent).
     *
     * @param list<Closure(): void> $jobs
     */
    public function run(array $jobs): void
    {
        foreach ($jobs as $job) {
            try {
                $job();
            } catch (\Throwable $e) {
                ($this->log)(sprintf('after response: %s: %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine()));
            }
        }
    }
}
