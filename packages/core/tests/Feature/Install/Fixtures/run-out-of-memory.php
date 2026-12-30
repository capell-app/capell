<?php

declare(strict_types=1);

use Capell\Core\Support\Install\InstallHelp;
use Capell\Core\Support\Install\OutOfMemoryAdvice;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;

// An application that PHP stops for want of memory after the installer has said what to do in that case.
// Ray, a tool for this repository's developers, has work of its own at the end of a program and would take the last memory.
foreach (require dirname($argv[1]) . '/composer/autoload_files.php' as $identifier => $file) {
    if (str_contains((string) $file, '/spatie/') && str_contains((string) $file, 'ray/')) {
        $GLOBALS['__composer_autoload_files'][$identifier] = true;
    }
}

require $argv[1];

$app = new Application(sys_get_temp_dir());
$app->instance('config', new Repository(['app' => ['debug' => false], 'logging' => ['default' => 'null', 'channels' => ['null' => ['driver' => 'null']], 'deprecations' => ['channel' => 'null']]]));
$app->instance('env', 'production');
$app->singleton(ExceptionHandler::class, Handler::class);
$loader = new ArrayLoader;
$loader->addMessages('en', 'install', ['memory' => ['advice' => 'Go on with: :command']], 'capell-core');
$app->instance('translator', new Translator($loader, 'en'));
new HandleExceptions()->bootstrap($app);

OutOfMemoryAdvice::arm($argv[2] === 'step' ? null : "php artisan capell:install '--site-type=blog'", InstallHelp::for(InstallHelp::OUT_OF_MEMORY, 'Allowed memory size exhausted'));

if ($argv[2] === 'finish') {
    return;
}

$held = [];
for ($pieces = 0; $pieces < 100_000; $pieces++) {
    $held[] = str_repeat('x', 4096);
}
