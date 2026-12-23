<?php

declare(strict_types=1);

// Setup page (see Handlers\SetupHandlers). Plain HTML with its own CSS file: no script,
// no style attribute, no <style> (the CSP allows none of that). All values go through $e().
// Only $v is available (the handler's data). The texts come from Http\PageText: $t() provides fixed HTML with
// escaped values, plain text (checks, errors) goes through $e().

/** @var array<string,mixed> $v */

$e = static fn(mixed $s): string => htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$lang = (string) $v['lang'];
$t = static fn(string $key, array $vars = []): string => \Tokenlore\Http\PageText::html($lang, $key, $vars);

$done = $v['done'] === true;
$sb = (string) $v['scriptBase'];
$dataPath = $v['dataPath'] ?? null;
$exposure = (string) $v['exposure'];
$base = (string) $v['base'];
// nginx compares decoded paths and separates arguments at spaces.
$nginx = static fn(string $s): string => str_contains($s, ' ') ? '"' . $s . '"' : $s;
?>
<!doctype html>
<html lang="<?= $e($lang) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $t($done ? 'setup.title.done' : 'setup.title.form') ?></title>
<link rel="stylesheet" href="<?= $e($v['css']) ?>">
</head>
<body>
<main>
<?php if (!$done) : ?>
<?= \Tokenlore\Http\PageText::switcher($lang) ?>
<?php endif; ?>
<?php
// Instructions for an open database, written once, shown in one place (form page and completion).
$exposureBlock = static function () use ($e, $t, $lang, $exposure, $sb, $dataPath, $base, $done, $nginx): void {
    $dataUrl = $base . '/' . ($dataPath ?? 'data') . '/';
    if ($exposure === 'exposed') : ?>
<section class="alert alert-danger" role="alert" aria-labelledby="warn-data">
<h2 id="warn-data"><?= $t('setup.exposed.title') ?></h2>
<p><?= $t('setup.exposed.p1') ?></p>
<p><?= $t('setup.exposed.p2') ?></p>
<h3><?= $t('setup.exposed.fixTitle') ?></h3>
<ol>
<li>
<p><?= $t('setup.exposed.fix1') ?></p>
<pre><code><?= $e("<?php\nreturn ['data_dir' => '" . \Tokenlore\Http\PageText::get($lang, 'setup.exposed.fix1Path') . "'];") ?></code></pre>
<p><?= $t('setup.exposed.fix1After') ?></p>
</li>
<li>
<p><?= $t('setup.exposed.fix2') ?></p>
<pre><code><?= $e('location ^~ ' . $nginx($sb . '/' . rawurldecode($dataPath ?? 'data') . '/') . " {\n    return 404;\n}") ?></code></pre>
</li>
<li>
<p><?= $t('setup.exposed.fix3') ?></p>
</li>
</ol>
<?php if ($done) : ?>
<p><?= $t('setup.exposed.afterDone') ?></p>
<?php else : ?>
<p><?= $t('setup.exposed.afterForm') ?></p>
<?php endif; ?>
</section>
<?php elseif ($exposure === 'unknown') : ?>
<section class="alert alert-note" aria-labelledby="note-data">
<h2 id="note-data"><?= $t('setup.unknown.title') ?></h2>
<p><?= $t('setup.unknown.p1') ?></p>
<p><?= $t('setup.unknown.p2', ['url' => $dataUrl]) ?></p>
</section>
<?php elseif ($exposure === 'protected') : ?>
<p class="line line-ok"><span class="badge badge-ok"><?= $t('badge.ok') ?></span> <?= $t('setup.protected') ?></p>
<?php elseif ($exposure === 'outside') : ?>
<p class="line line-ok"><span class="badge badge-ok"><?= $t('badge.ok') ?></span> <?= $t('setup.outside') ?></p>
<?php endif;
};
?>

<?php if ($done) : ?>
<h1><?= $t('setup.title.done') ?></h1>
<p class="lead"><?= $t('setup.done.lead', ['name' => $v['username']]) ?></p>
<p><a class="button" href="<?= $e($v['next']) ?>"><?= $t('setup.done.next') ?></a></p>

<?php $exposureBlock(); ?>

<h2><?= $t('setup.done.stepsTitle') ?></h2>
<ol>
<li><?= $t('setup.done.step1') ?></li>
<li><?= $t('setup.done.step2') ?></li>
<li><?= $t('setup.done.step3') ?></li>
<li><?= $t('setup.done.step4') ?></li>
<li><?= $t('setup.done.step5') ?></li>
</ol>
<?php if ($v['storedUrl'] !== null) : ?>
<p class="muted"><?= $t('setup.done.stored', ['url' => $v['storedUrl']]) ?></p>
<?php else : ?>
<p class="muted"><?= $t('setup.done.notStored') ?></p>
<?php endif; ?>
<?php if (($v['rewrite'] ?? null) === null) : ?>
<p class="muted"><?= $t('setup.done.rewriteUnknown', ['base' => $base]) ?></p>
<?php endif; ?>

<?php else : ?>
<h1><?= $t('setup.title.form') ?></h1>
<p class="lead"><?= $t('setup.lead') ?></p>

<section class="alert alert-important" aria-labelledby="first-account">
<h2 id="first-account"><?= $t('setup.first.title') ?></h2>
<p><?= $t('setup.first.p1') ?></p>
<p><?= $t('setup.first.p2') ?></p>
</section>

<?php if ($v['errors'] !== []) : ?>
<section class="alert alert-danger" role="alert" aria-labelledby="form-errors">
<h2 id="form-errors"><?= $t('setup.errors.title') ?></h2>
<ul>
<?php foreach ($v['errors'] as $error) : ?>
<li><?= $e($error) ?></li>
<?php endforeach; ?>
</ul>
</section>
<?php endif; ?>

<h2><?= $t('setup.checks.title') ?></h2>
<ul class="checks">
<?php foreach ($v['checks'] as $check) :
    $critical = in_array($check['name'], $v['critical'], true);
    [$class, $label] = $check['ok'] ? ['ok', $t('badge.ok')] : ($critical ? ['fail', $t('badge.fail')] : ['warn', $t('badge.warn')]);
    ?>
<li class="check check-<?= $class ?>">
<p class="check-title"><span class="badge badge-<?= $class ?>"><?= $label ?></span> <strong><?= $e($check['label']) ?></strong></p>
<p class="check-hint"><?= $e($check['hint']) ?></p>
</li>
<?php endforeach; ?>
</ul>

<?php if ($v['blocking']) : ?>
<section class="alert alert-danger" role="alert">
<p><?= $t('setup.checks.blocking') ?></p>
</section>
<?php else : ?>

<h2><?= $t('setup.db.title') ?></h2>
<?php $exposureBlock(); ?>

<?php if ($v['rewrite'] === true) : ?>
<p class="line line-ok"><span class="badge badge-ok"><?= $t('badge.ok') ?></span> <?= $t('setup.rewrite.ok', ['base' => $base]) ?></p>
<?php elseif ($v['rewrite'] === false) : ?>
<section class="alert alert-warn" aria-labelledby="note-rewrite">
<h2 id="note-rewrite"><?= $t('setup.rewrite.failTitle') ?></h2>
<p><?= $t('setup.rewrite.failP1') ?></p>
<p><code><?= $e($v['storedUrl']) ?></code></p>
<p><?= $t('setup.rewrite.failP2') ?></p>
<pre><code><?= $e('rewrite ' . $nginx('^' . $sb . '/(api/.*|healthz)$') . ' ' . $nginx($sb . '/index.php') . ' last;') ?></code></pre>
</section>
<?php else : ?>
<p class="line line-note"><span class="badge badge-note"><?= $t('badge.unclear') ?></span> <?= $t('setup.rewrite.unknown', ['base' => $base]) ?></p>
<?php endif; ?>

<?php if (($v['authorization'] ?? null) === false) : ?>
<section class="alert alert-warn" aria-labelledby="note-auth">
<h2 id="note-auth"><?= $t('setup.auth.title') ?></h2>
<p><?= $t('setup.auth.p1') ?></p>
<p><?= $t('setup.auth.p2') ?></p>
<pre><code>CGIPassAuth On
SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1</code></pre>
<p><?= $t('setup.auth.p3') ?></p>
</section>
<?php endif; ?>

<?php if ($exposure === 'exposed') : ?>
<section class="alert alert-danger" role="alert">
<p><?= $t('setup.exposedBlocking') ?></p>
</section>
<?php else : ?>
<h2><?= $t('setup.proof.title') ?></h2>
<p><?= $t('setup.proof.lead') ?></p>
<ol>
<li><?= $t('setup.proof.step1', ['file' => $v['proofFile']]) ?></li>
<li><?= $t('setup.proof.step2', ['code' => $v['proofCode']]) ?></li>
<?php if ($dataPath !== null) : ?>
<li><?= $t('setup.proof.step3', ['folder' => rawurldecode($dataPath)]) ?></li>
<?php else : ?>
<li><?= $t('setup.proof.step3Custom') ?></li>
<?php endif; ?>
</ol>
<p class="hint"><?= $t('setup.proof.hint', ['file' => $v['proofFile']]) ?></p>
<?php if ($v['proofPresent']) : ?>
<p class="line line-ok"><span class="badge badge-ok"><?= $t('badge.ok') ?></span> <?= $t('setup.proof.found') ?></p>
<?php else : ?>
<p class="line line-note"><span class="badge badge-note"><?= $t('badge.open') ?></span> <?= $t('setup.proof.missing') ?></p>
<?php endif; ?>

<h2><?= $t('setup.account.title') ?></h2>
<?php if (!$v['https']) : ?>
<p class="alert alert-warn"><?= $t('setup.account.http') ?></p>
<?php endif; ?>
<form method="post" action="<?= $e($v['action']) ?>">
<input type="hidden" name="csrf" value="<?= $e($v['csrf']) ?>">

<div class="field">
<label for="username"><?= $t('setup.field.username') ?></label>
<p class="hint" id="username-hint"><?= $t('setup.field.usernameHint') ?></p>
<input type="text" id="username" name="username" value="<?= $e($v['username']) ?>" required minlength="3" maxlength="32" pattern="[a-z0-9._\-]{3,32}" autocomplete="username" autocapitalize="none" spellcheck="false" aria-describedby="username-hint">
</div>

<div class="field">
<label for="password"><?= $t('setup.field.password') ?></label>
<p class="hint" id="password-hint"><?= $t('setup.field.passwordHint') ?></p>
<input type="password" id="password" name="password" required minlength="12" autocomplete="new-password" aria-describedby="password-hint">
</div>

<div class="field">
<label for="password2"><?= $t('setup.field.password2') ?></label>
<input type="password" id="password2" name="password2" required minlength="12" autocomplete="new-password">
</div>

<div class="field">
<p class="check-line">
<input type="checkbox" id="trust_proxy" name="trust_proxy" value="1"<?= $v['proxySuggested'] ? ' checked' : '' ?> aria-describedby="proxy-hint">
<label for="trust_proxy"><?= $t('setup.field.proxy') ?></label>
</p>
<p class="hint" id="proxy-hint">
<?php if ($v['proxySuggested']) : ?>
<?= $t('setup.field.proxyDetected') ?>
<?php else : ?>
<?= $t('setup.field.proxyHint') ?>
<?php endif; ?>
</p>
</div>

<p><button type="submit" class="button"><?= $t('setup.submit') ?></button></p>
<p class="muted"><?= $t('setup.submitNote') ?></p>
</form>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
</main>
</body>
</html>
