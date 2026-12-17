<?php

declare(strict_types=1);

use App\Core\App;
use App\Core\Request;
use App\Http\Kernel;

// php -S: let the built-in server send real files itself.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

// The project folder. If this file was copied into public_html on shared hosting, point it at
// the project instead, for example: $root = dirname(__DIR__) . '/datascan';
$root = dirname(__DIR__);

require $root . '/vendor/autoload.php';

$app = App::boot($root);
(new Kernel($app))->handle(Request::fromGlobals())->send();
