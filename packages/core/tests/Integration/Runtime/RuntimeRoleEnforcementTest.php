<?php

declare(strict_types=1);

use Capell\Core\Exceptions\RuntimeRoleMisconfiguredException;
use Symfony\Component\Process\Process;

it('refuses to boot a public node whose host never called the runtime-role bootstrap', function (string $role): void {
    $result = runRuntimeRoleEnforcementFixture($role, 'unbootstrapped');

    expect($result)->toHaveKey('error')
        ->and($result['exception'])->toBe(RuntimeRoleMisconfiguredException::class)
        ->and($result['error'])->toContain('RuntimeRoleBootstrap::configure($app)', $role);
})->with(['public', 'authoring']);

it('keeps the combined role and the Doctor command bootable without the bootstrap call', function (string $role, string $state): void {
    expect(runRuntimeRoleEnforcementFixture($role, $state))->toBe(['registered' => true]);
})->with([
    'combined needs no bootstrap' => ['combined', 'unbootstrapped'],
    'doctor can inspect a misconfigured node' => ['public', 'unbootstrapped-doctor'],
]);

it('refuses a split role whose cache path is pinned by the process environment', function (string $role, string $variable): void {
    $result = runRuntimeRoleEnforcementFixture($role, 'bootstrapped', [$variable => '/shared/cache/pinned.php']);

    expect($result['exception'] ?? null)->toBe(RuntimeRoleMisconfiguredException::class)
        ->and($result['error'])
        ->toContain($variable, '/shared/cache/pinned.php', '/capell-runtime/' . $role . '/', 'Unset ' . $variable);
})->with([
    'public config cache' => ['public', 'APP_CONFIG_CACHE'],
    'public routes cache' => ['public', 'APP_ROUTES_CACHE'],
    'authoring services cache' => ['authoring', 'APP_SERVICES_CACHE'],
    'authoring events cache' => ['authoring', 'APP_EVENTS_CACHE'],
    'public packages cache' => ['public', 'APP_PACKAGES_CACHE'],
]);

it('lets a split role build its configuration and routes into its own named staging directory', function (string $role): void {
    $staging = '{base}/bootstrap/cache/capell-runtime/' . $role . '/.staging-rebuild-1';
    $result = runRuntimeRoleEnforcementFixture($role, 'bootstrapped', [
        'CAPELL_RUNTIME_CACHE_STAGING' => 'rebuild-1',
        'APP_CONFIG_CACHE' => $staging . '/config.php',
        'APP_ROUTES_CACHE' => $staging . '/routes-v7.php',
        'RUNTIME_ROLE_FIXTURE_COMMAND' => 'config:cache',
    ]);

    expect($result)->not->toHaveKey('error')
        ->and($result['config_cache'])->toEndWith('/capell-runtime/' . $role . '/.staging-rebuild-1/config.php')
        ->and($result['routes_cache'])->toEndWith('/capell-runtime/' . $role . '/.staging-rebuild-1/routes-v7.php')
        ->and($result['packages_cache'])->toEndWith('/capell-runtime/' . $role . '/packages.php')
        ->and($result['services_cache'])->toEndWith('/capell-runtime/' . $role . '/services.php')
        ->and($result['events_cache'])->toEndWith('/capell-runtime/' . $role . '/events.php');
})->with(['public', 'authoring']);

it('still refuses a split role cache path that is not the named staging build', function (string $variable, string $path): void {
    $result = runRuntimeRoleEnforcementFixture('public', 'bootstrapped', [
        'CAPELL_RUNTIME_CACHE_STAGING' => 'rebuild-1',
        $variable => $path,
        'RUNTIME_ROLE_FIXTURE_COMMAND' => 'route:cache',
    ]);

    expect($result['exception'] ?? null)->toBe(RuntimeRoleMisconfiguredException::class)
        ->and($result['error'])->toContain($variable, 'Unset ' . $variable);
})->with([
    'shared configuration cache' => ['APP_CONFIG_CACHE', '/shared/cache/config.php'],
    'the other role staging build' => ['APP_CONFIG_CACHE', '{base}/bootstrap/cache/capell-runtime/authoring/.staging-rebuild-1/config.php'],
    'another staging build' => ['APP_ROUTES_CACHE', '{base}/bootstrap/cache/capell-runtime/public/.staging-rebuild-2/routes-v7.php'],
    'a staged services cache' => ['APP_SERVICES_CACHE', '{base}/bootstrap/cache/capell-runtime/public/.staging-rebuild-1/services.php'],
]);

it('refuses a staging build name that could leave the role directory', function (): void {
    // Without the name check this exact path would be the staged file, and public would boot on authoring's cache.
    $result = runRuntimeRoleEnforcementFixture('public', 'bootstrapped', [
        'CAPELL_RUNTIME_CACHE_STAGING' => 'x/../../authoring',
        'APP_CONFIG_CACHE' => '{base}/bootstrap/cache/capell-runtime/public/.staging-x/../../authoring/config.php',
        'RUNTIME_ROLE_FIXTURE_COMMAND' => 'config:cache',
    ]);

    expect($result['exception'] ?? null)->toBe(RuntimeRoleMisconfiguredException::class)
        ->and($result['error'])->toContain('[x/../../authoring] is not valid');
});

it('refuses a staging build to any process that is not building a cache', function (?string $command): void {
    $staging = '{base}/bootstrap/cache/capell-runtime/public/.staging-rebuild-1';
    $result = runRuntimeRoleEnforcementFixture('public', 'bootstrapped', [
        'CAPELL_RUNTIME_CACHE_STAGING' => 'rebuild-1',
        'APP_CONFIG_CACHE' => $staging . '/config.php',
        'APP_ROUTES_CACHE' => $staging . '/routes-v7.php',
        ...($command === null ? [] : ['RUNTIME_ROLE_FIXTURE_COMMAND' => $command]),
    ]);

    expect($result['exception'] ?? null)->toBe(RuntimeRoleMisconfiguredException::class)
        ->and($result['error'])->toContain('APP_CONFIG_CACHE', '.staging-rebuild-1');
})->with([
    'a queue worker' => 'queue:work',
    'a web request' => null,
]);

it('keeps the documented per-command cache override working for the combined role', function (): void {
    $result = runRuntimeRoleEnforcementFixture('combined', 'bootstrapped', ['APP_CONFIG_CACHE' => '/tmp/no-config.php']);

    // The fixture's ordering provider asserts role paths, so the override surfaces as its own
    // error; the point is that Capell does not refuse it the way it refuses a split role.
    expect($result['exception'] ?? null)->not->toBe(RuntimeRoleMisconfiguredException::class);
});

/**
 * @param  array<string, string>  $environment
 * @return array<string, mixed>
 */
function runRuntimeRoleEnforcementFixture(string $role, string $state, array $environment = []): array
{
    $repositoryPath = dirname(__DIR__, 5);
    $process = new Process([
        PHP_BINARY,
        $repositoryPath . '/tests/fixtures/RuntimeRole/boot-runtime-role.php',
        $role,
        $state,
    ], $repositoryPath, [
        'CAPELL_TESTBENCH_RUNTIME_ROLE' => false,
        'APP_CONFIG_CACHE' => false,
        'APP_PACKAGES_CACHE' => false,
        'APP_SERVICES_CACHE' => false,
        'APP_ROUTES_CACHE' => false,
        'APP_EVENTS_CACHE' => false,
        'CAPELL_RUNTIME_CACHE_STAGING' => false,
        'RUNTIME_ROLE_FIXTURE_COMMAND' => false,
        ...$environment,
    ]);
    $process->run();

    $result = json_decode($process->getOutput(), true);

    expect($result)->toBeArray('Fixture output: ' . $process->getOutput() . $process->getErrorOutput());

    return $result;
}
