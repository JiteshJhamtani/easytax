<?php

use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

if (is_file($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';

// The previous release's route cache may not include the updater yet.
$app->instance('routes.cached', false);
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__.'/index.php';

$app->handleRequest(Request::capture());
