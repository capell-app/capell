<?php

declare(strict_types=1);

use Capell\Tests\AbstractTestCase;
use Illuminate\Foundation\Application;
use Illuminate\Support\Env;

// Coverage sets CAPELL_TESTBENCH_RUNTIME_ROLE; the ordinary test runs do not. An application
// that is already booted when Testbench receives it ignores everything a test declares for
// boot, so those tests passed on pull requests and failed on every release.
it('hands Testbench an application that has not booted, with and without the runtime role', function (string $role): void {
    $bootstrapFile = new ReflectionProperty(AbstractTestCase::class, 'cacheApplicationBootstrapFile');
    $originalBootstrapFile = $bootstrapFile->getValue();
    $originalRole = getenv('CAPELL_TESTBENCH_RUNTIME_ROLE');
    $keys = ['APP_CONFIG_CACHE', 'APP_PACKAGES_CACHE', 'APP_SERVICES_CACHE', 'APP_ROUTES_CACHE', 'APP_EVENTS_CACHE'];
    $originalPaths = array_map(getenv(...), array_combine($keys, $keys));

    try {
        putenv('CAPELL_TESTBENCH_RUNTIME_ROLE=' . $role);
        $bootstrapFile->setValue(null, null);

        $application = new ReflectionMethod($this, 'resolveApplication')->invoke($this);

        expect($application)->toBeInstanceOf(Application::class)
            ->and($application->hasBeenBootstrapped())->toBeFalse()
            ->and($application->isBooted())->toBeFalse();
    } finally {
        putenv($originalRole === false ? 'CAPELL_TESTBENCH_RUNTIME_ROLE' : 'CAPELL_TESTBENCH_RUNTIME_ROLE=' . $originalRole);
        foreach ($originalPaths as $key => $path) {
            $path === false ? Env::getRepository()->clear($key) : Env::getRepository()->set($key, $path);
            putenv($path === false ? $key : $key . '=' . $path);
        }

        $bootstrapFile->setValue(null, $originalBootstrapFile);
        $this->refreshApplication();
    }
})->with(['role' => 'true', 'ordinary' => 'false']);
