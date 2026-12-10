<?php

declare(strict_types=1);

/**
 * Class autoloader for the BNT\ namespace (PSR-4: BNT\Foo\Bar => src/Foo/Bar.php).
 * Replaces Composer; include this file once from every entry point.
 */

if (PHP_VERSION_ID < 80400) {
    throw new \RuntimeException('BlackNova Traders requires PHP 8.4 or newer; this is PHP ' . PHP_VERSION . '.');
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'BNT\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
