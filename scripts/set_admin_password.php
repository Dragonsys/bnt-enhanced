#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Set or change the admin password: saves its hash in config/local.php (the file the web installer writes).
 *
 *   php scripts/set_admin_password.php           asks for the new password twice (not shown as you type)
 *   php scripts/set_admin_password.php --stdin   reads it from the first line of standard input
 *
 * ADMIN_PASSWORD_HASH, when set in the web server's environment, still overrides the saved password.
 */

require_once __DIR__ . '/../src/autoload.php';

use BNT\Core\LocalConfig;

$config = require __DIR__ . '/../config/config.php';
$min = (int)($config['security']['password_min_length'] ?? 8);
$max = (int)($config['security']['password_max_length'] ?? 72);

$readHidden = function (string $prompt): string {
    fwrite(STDOUT, $prompt);
    $tty = DIRECTORY_SEPARATOR === '/' && function_exists('posix_isatty') && posix_isatty(STDIN);
    if ($tty) {
        shell_exec('stty -echo');
    }
    $line = fgets(STDIN);
    if ($tty) {
        shell_exec('stty echo');
        fwrite(STDOUT, "\n");
    }
    return rtrim((string)$line, "\r\n");
};

if (in_array('--stdin', $argv, true)) {
    $password = rtrim((string)fgets(STDIN), "\r\n");
    $confirm = $password;
} else {
    $password = $readHidden('New admin password: ');
    $confirm = $readHidden('Again: ');
}

if (strlen($password) < $min || strlen($password) > $max) {
    fwrite(STDERR, "The admin password must be $min to $max characters.\n");
    exit(1);
}
if ($password !== $confirm) {
    fwrite(STDERR, "The two passwords do not match.\n");
    exit(1);
}

$saved = LocalConfig::save(['security' => ['admin_password' => password_hash($password, PASSWORD_DEFAULT)]]);
if (!$saved['ok']) {
    fwrite(STDERR, $saved['error'] . "\nCreate " . LocalConfig::path() . " with this content:\n\n" . $saved['contents']);
    exit(1);
}
echo 'Admin password saved in ' . LocalConfig::path() . ".\n";
if (getenv('ADMIN_PASSWORD_HASH')) {
    echo "Note: ADMIN_PASSWORD_HASH is set in this shell; where the web server has it too, it overrides the saved password.\n";
}
