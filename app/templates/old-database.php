<?php

declare(strict_types=1);

// Seite bei einer Datenbank vom Stand vor dem Plugin-Archiv (siehe Handlers\OldDatabaseHandlers). Schlichtes HTML mit
// setup.css, ohne Skript und ohne Inline-Stil (CSP). Alle Werte laufen durch $e(), die Texte (festes HTML) kommen aus
// Http\PageText. Verfügbar ist nur $v.

/** @var array<string,mixed> $v */

$e = static fn(mixed $s): string => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$lang = (string) $v['lang'];
$t = static fn(string $key): string => \Tokenlore\Http\PageText::html($lang, $key);
?>
<!doctype html>
<html lang="<?= $e($lang) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $t('old.title') ?></title>
<link rel="stylesheet" href="<?= $e($v['css']) ?>">
</head>
<body>
<main>
<?= \Tokenlore\Http\PageText::switcher($lang) ?>
<h1><?= $t('old.h1') ?></h1>
<section class="alert alert-important" role="alert" aria-labelledby="old-db">
<h2 id="old-db"><?= $t('old.whatTitle') ?></h2>
<p><?= $t('old.what') ?></p>
</section>
<h2><?= $t('old.stepsTitle') ?></h2>
<ol>
<li><p><?= $t('old.step1') ?></p></li>
<li><p><?= $t('old.step2') ?></p></li>
<li><p><?= $t('old.step3') ?></p></li>
<li><p><?= $t('old.step4') ?></p></li>
</ol>
</main>
</body>
</html>
