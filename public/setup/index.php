<?php

declare(strict_types=1);

// The web installer. It deletes this folder when it has finished; it also refuses to run once the game is installed.
// See docs/INSTALL.md.

require_once __DIR__ . '/../../src/autoload.php';

$config = require __DIR__ . '/../../config/config.php';
(new \BNT\Controllers\SetupController($config, new \BNT\Core\Session(), __DIR__))->handle();
