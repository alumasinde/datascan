<?php

declare(strict_types=1);

use App\Core\App;
use App\Core\Request;
use App\Http\Kernel;

// php -S: let the built-in server send real files itself.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

require dirname(__DIR__) . '/vendor/autoload.php';

$app = App::boot(dirname(__DIR__));
(new Kernel($app))->handle(Request::fromGlobals())->send();
