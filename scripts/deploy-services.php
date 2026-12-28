<?php

use Symfony\Component\Console\Input\ArgvInput;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

define('LARAVEL_START', microtime(true));

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';

exit($app->handleCommand(new ArgvInput([
    $argv[0], 'services:deploy', '--no-interaction', ...array_slice($argv, 1),
])));
