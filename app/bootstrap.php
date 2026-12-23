<?php

declare(strict_types=1);

// Autoloader without Composer: Tokenlore\Foo\Bar lives in app/src/Foo/Bar.php.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Tokenlore\\';
    if (!str_starts_with($class, $prefix) || str_starts_with($class, 'Tokenlore\\Tests\\')) {
        return;
    }
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

// Warnings and notices become exceptions so that no error slips through silently. Notices about deprecated
// language features (E_DEPRECATED) go only to the log: a newer PHP version should not take down the site.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    if (($severity & (E_DEPRECATED | E_USER_DEPRECATED)) !== 0) {
        error_log(sprintf('Deprecated: %s in %s:%d', $message, $file, $line));
        return true;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});
