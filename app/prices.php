<?php

// Listenpreise von Anthropic für die eigene API, in US-Dollar. Reine Daten, gelesen von Stats\Prices; ein neuer Preis
// kommt nur mit einer neuen Version, der Server lädt nie selbst welche.
// Quelle: https://platform.claude.com/docs/en/about-claude/pricing.md, für frühere Tage deren Fassungen im Internet-Archiv
// (web.archive.org).
//
// checked:    Tag, an dem die Liste zuletzt ganz mit der Preisseite übereinstimmte.
// web_search: Preis je Websuche.
// us:         Faktor auf alle Token-Preise bei inference_geo „us“, erst für Modelle ab Version from_version.
// batch:      Faktor auf alle Token-Preise bei service_tier „batch“.
// models:     je Modell (claude-<familie>-<version>, ohne Datum) seine Preise, der älteste zuerst. Ein Eintrag gilt ab
//             from, 0 Uhr UTC, bis zum nächsten; der erste gilt auch für alle Tage davor (sein from ist nur der erste
//             belegte Tag). Alte Einträge und Modelle, die von der Preisseite verschwunden sind, bleiben stehen: Frühere
//             Anfragen rechnen weiter mit ihnen.
//   token:    je Million Token: Eingabe, Cache schreiben 5 min, Cache schreiben 1 h, Cache lesen, Ausgabe.
//   fast:     Fast-Modus, je Million Token: Eingabe, Ausgabe. Die Cache-Preise folgen daraus im selben Verhältnis zur
//             Eingabe wie bei token.
//   large:    höhere Preise (wie token) für die ganze Anfrage, wenn Eingabe samt Cache mehr als over Token hat.
//   Ein Eintrag ohne fast oder large heißt: Ab seinem Tag gilt dafür der normale Preis (token).

declare(strict_types=1);

return [
    'checked' => '2026-12-23',
    'web_search' => 0.01,
    'us' => ['factor' => 1.1, 'from_version' => '4.6'],
    'batch' => 0.5,
    'models' => [
        'claude-fable-5-2' => [['from' => '2026-11-11', 'token' => [8, 10, 16, 0.20, 40], 'fast' => [16, 80]]],
        'claude-mythos-5-2' => [['from' => '2026-11-11', 'token' => [8, 10, 16, 0.20, 40], 'fast' => [16, 80]]],
        'claude-fable-5-1' => [['from' => '2026-09-12', 'token' => [10, 12.50, 20, 0.25, 50]]],
        'claude-mythos-5-1' => [['from' => '2026-09-12', 'token' => [10, 12.50, 20, 0.25, 50]]],
        'claude-fable-5' => [['from' => '2026-06-11', 'token' => [10, 12.50, 20, 1, 50]]],
        'claude-mythos-5' => [['from' => '2026-06-11', 'token' => [10, 12.50, 20, 1, 50]]],
        'claude-opus-5-6' => [['from' => '2026-12-22', 'token' => [4, 5, 8, 0.20, 20], 'fast' => [8, 40]]],
        'claude-opus-5-5' => [['from' => '2026-10-03', 'token' => [4, 5, 8, 0.20, 20], 'fast' => [8, 40]]],
        'claude-opus-5' => [['from' => '2026-09-12', 'token' => [5, 6.25, 10, 0.50, 25], 'fast' => [10, 50]]],
        'claude-opus-4-8' => [['from' => '2026-06-11', 'token' => [5, 6.25, 10, 0.50, 25], 'fast' => [10, 50]]],
        'claude-opus-4-7' => [['from' => '2026-06-11', 'token' => [5, 6.25, 10, 0.50, 25], 'fast' => [30, 150]]],
        'claude-opus-4-6' => [
            ['from' => '2026-06-11', 'token' => [5, 6.25, 10, 0.50, 25], 'fast' => [30, 150]],
            // Fassung vom 2026-07-19: seit dem 2026-06-29 laufen Fast-Anfragen in normaler Geschwindigkeit zum normalen Preis.
            ['from' => '2026-06-29', 'token' => [5, 6.25, 10, 0.50, 25]],
        ],
        'claude-opus-4-5' => [['from' => '2026-06-11', 'token' => [5, 6.25, 10, 0.50, 25]]],
        'claude-opus-4-1' => [['from' => '2026-06-11', 'token' => [15, 18.75, 30, 1.50, 75]]],
        'claude-opus-4' => [['from' => '2026-06-11', 'token' => [15, 18.75, 30, 1.50, 75]]],
        'claude-sonnet-5-6' => [['from' => '2026-12-22', 'token' => [2, 2.50, 4, 0.10, 10]]],
        'claude-sonnet-5-5' => [
            ['from' => '2026-10-03', 'token' => [2, 2.50, 4, 0.20, 10]],
            // HTML-Fassungen: am 2026-10-07 um 21:15 UTC noch 0,20 $, am 2026-10-08 um 04:32 UTC 0,10 $.
            ['from' => '2026-10-08', 'token' => [2, 2.50, 4, 0.10, 10]],
        ],
        // Zum Start als Einführungspreis bis 2026-08-31 angekündigt; die Erhöhung auf 3 $ / 15 $ kam nie.
        'claude-sonnet-5' => [['from' => '2026-07-19', 'token' => [2, 2.50, 4, 0.20, 10]]],
        'claude-sonnet-4-6' => [['from' => '2026-06-11', 'token' => [3, 3.75, 6, 0.30, 15]]],
        'claude-sonnet-4-5' => [['from' => '2026-06-11', 'token' => [3, 3.75, 6, 0.30, 15]]],
        'claude-sonnet-4' => [['from' => '2026-06-11', 'token' => [3, 3.75, 6, 0.30, 15]]],
        'claude-haiku-5-5' => [['from' => '2026-10-07', 'token' => [0.10, 0.125, 0.20, 0.01, 0.50],
            'large' => ['over' => 100_000, 'token' => [0.50, 0.625, 1, 0.05, 2.50]]]],
        'claude-haiku-4-5' => [['from' => '2026-06-11', 'token' => [1, 1.25, 2, 0.10, 5]]],
        'claude-haiku-3-5' => [['from' => '2026-06-11', 'token' => [0.80, 1, 1.60, 0.08, 4]]],
    ],
];
