<?php

// Anthropic's list prices for its own API, in US dollars. Pure data, read by Stats\Prices; a new price
// comes only with a new version, the server never downloads any itself.
// Source: https://platform.claude.com/docs/en/about-claude/pricing.md, for earlier days its versions in the Internet Archive
// (web.archive.org).
//
// checked:    day on which the list last matched the pricing page completely.
// web_search: price per web search.
// us:         factor on all token prices with inference_geo "us", only for models from version from_version on.
// batch:      factor on all token prices with service_tier "batch".
// models:     per model (claude-<family>-<version>, without date) its prices, the oldest first. An entry applies from
//             from, 0:00 UTC, until the next one; the first also applies to all days before (its from is only the first
//             documented day). Old entries and models that have disappeared from the pricing page stay: earlier
//             requests keep being calculated with them.
//   token:    per million tokens: input, cache write 5 min, cache write 1 h, cache read, output.
//   fast:     fast mode, per million tokens: input, output. The cache prices follow from it in the same ratio to the
//             input as for token.
//   large:    higher prices (like token) for the whole request if input including cache has more than over tokens.
//   An entry without fast or large means: from its day on the normal price (token) applies for that.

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
            // Version of 2026-07-19: since 2026-06-29 fast requests run at normal speed at the normal price.
            ['from' => '2026-06-29', 'token' => [5, 6.25, 10, 0.50, 25]],
        ],
        'claude-opus-4-5' => [['from' => '2026-06-11', 'token' => [5, 6.25, 10, 0.50, 25]]],
        'claude-opus-4-1' => [['from' => '2026-06-11', 'token' => [15, 18.75, 30, 1.50, 75]]],
        'claude-opus-4' => [['from' => '2026-06-11', 'token' => [15, 18.75, 30, 1.50, 75]]],
        'claude-sonnet-5-6' => [['from' => '2026-12-22', 'token' => [2, 2.50, 4, 0.10, 10]]],
        'claude-sonnet-5-5' => [
            ['from' => '2026-10-03', 'token' => [2, 2.50, 4, 0.20, 10]],
            // HTML versions: on 2026-10-07 at 21:15 UTC still $0.20, on 2026-10-08 at 04:32 UTC $0.10.
            ['from' => '2026-10-08', 'token' => [2, 2.50, 4, 0.10, 10]],
        ],
        // Announced at launch as an introductory price until 2026-08-31; the increase to $3 / $15 never came.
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
