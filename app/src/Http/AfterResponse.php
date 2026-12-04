<?php

declare(strict_types=1);

namespace Tokenlore\Http;

use Closure;

// Sendet die Antwort und führt danach die angehängte Arbeit aus (Response::withAfter), etwa den Versand einer
// Code-Mail. So verrät die Antwortdauer nicht, ob eine Mail rausging (Erfolgssatz 12: „Passwort vergessen?“, und beim
// Code für eine eigene Adresse, ob sie vergeben ist).
//
// - Mit PHP-FPM (fastcgi_finish_request) oder LiteSpeed (litespeed_finish_request): Antwort senden, Anfrage beim
//   Webserver abschließen, dann die Arbeit.
// - Ohne beides: Antwort mit Content-Length und Connection: close senden und leeren, dann die Arbeit, dann warten, bis
//   PAD_SECONDS seit Anfang der Anfrage vergangen sind. Kommt das Leeren beim Browser nicht an (Puffer im Webserver),
//   sieht er die Antwort erst nach dieser Wartezeit, aber auf jedem Weg gleich spät. Damit die Arbeit die Wartezeit
//   nicht überschreitet, verschickt der Server Mails auf diesem Weg mit der Grenze MAIL_SECONDS (app/routes.php).
//
// Ohne angehängte Arbeit sendet emit() die Antwort wie Response::send.
final class AfterResponse
{
    /** Ohne Abschluss vorab (finisher): so lange (Sekunden ab Anfang der Anfrage) dauert jede Anfrage mit Arbeit danach. */
    public const PAD_SECONDS = 5.0;
    /** Ohne Abschluss vorab (finisher): Grenze für einen SMTP-Versand nach der Antwort, deutlich unter PAD_SECONDS. */
    public const MAIL_SECONDS = 4.0;
    /** Funktionen, mit denen PHP die Anfrage vor der Arbeit abschließt: PHP-FPM, LiteSpeed (LSAPI). */
    public const FINISHERS = ['fastcgi_finish_request', 'litespeed_finish_request'];

    private readonly ?Closure $finishRequest;
    private readonly Closure $flush;
    private readonly Closure $now;
    private readonly Closure $sleep;
    private readonly Closure $log;

    /**
     * @param (callable(): mixed)|null $finishRequest schließt die Anfrage beim Webserver ab (finisher());
     *        null: gibt es nicht
     * @param callable(): void $flush leert die Ausgabepuffer zum Browser
     * @param callable(): float $now Sekunden (microtime(true))
     * @param callable(float): void $sleep wartet so viele Sekunden
     * @param callable(string): void $log Fehlerprotokoll für Arbeit, die mit einer Ausnahme endet
     */
    public function __construct(?callable $finishRequest, callable $flush, callable $now, callable $sleep, callable $log)
    {
        $this->finishRequest = $finishRequest === null ? null : Closure::fromCallable($finishRequest);
        $this->flush = Closure::fromCallable($flush);
        $this->now = Closure::fromCallable($now);
        $this->sleep = Closure::fromCallable($sleep);
        $this->log = Closure::fromCallable($log);
    }

    /** Für index.php: die Funktionen von PHP. */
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
        );
    }

    /**
     * Die einzige Stelle, die erkennt, ob PHP die Anfrage vor der Arbeit abschließen kann: der Name der Funktion dafür
     * (FINISHERS, die erste vorhandene) oder null. Auch der Mailversand fragt hier (mail() nur mit Abschluss vorab,
     * Mail\MailFile).
     *
     * @param (callable(string): bool)|null $exists Ersatz für function_exists (Tests)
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
     * Kann PHP die Anfrage vor der Arbeit abschließen (PHP-FPM oder LiteSpeed)?
     *
     * @param (callable(string): bool)|null $exists Ersatz für function_exists (Tests)
     */
    public static function canFinishEarly(?callable $exists = null): bool
    {
        return self::finisher($exists) !== null;
    }

    /**
     * Sendet $response (ohne Inhalt bei $withBody = false, also HEAD) und führt danach ihre Arbeit aus.
     *
     * @param float $start Anfang der Anfrage in Sekunden (REQUEST_TIME_FLOAT)
     */
    public function emit(Response $response, bool $withBody, float $start): void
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
        // Bricht der Browser nach der Antwort ab, soll die Arbeit trotzdem zu Ende laufen.
        ignore_user_abort(true);
        self::closing($response)->send($withBody);
        ($this->flush)();
        $this->run($jobs);
        $wait = $start + self::PAD_SECONDS - ($this->now)();
        if ($wait > 0) {
            ($this->sleep)($wait);
        }
    }

    /**
     * Die Antwort für den Weg ohne Abschluss vorab: Mit Content-Length und Connection: close weiß der Browser, dass
     * sie vollständig ist, auch wenn PHP danach noch arbeitet.
     */
    public static function closing(Response $response): Response
    {
        return $response->withHeader('Content-Length', (string) strlen($response->body))->withHeader('Connection', 'close');
    }

    /**
     * Führt die Arbeit aus; eine Ausnahme landet im Fehlerprotokoll und hält die übrige Arbeit nicht auf (die Antwort ist
     * schon gesendet).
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
