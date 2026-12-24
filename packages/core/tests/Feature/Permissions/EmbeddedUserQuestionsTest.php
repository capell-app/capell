<?php

declare(strict_types=1);

use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Permissions\RoleTemplate;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\EmbeddedUserQuestions;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Tests\Support\ScopedHostUser;
use Capell\Core\Tests\Support\StockHostUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

beforeEach(function (): void {
    config(['capell.install.mode' => 'embedded']);
    $this->morphMap = Relation::morphMap();
    Relation::morphMap(['stock-host-user' => StockHostUser::class, 'scoped-host-user' => ScopedHostUser::class]);

    $templates = Mockery::mock(RoleTemplatePermissions::class);
    $templates->shouldReceive('permissionsFor')->andReturnUsing(static fn (RoleTemplate $template): array => $template === RoleTemplate::Author
        ? ['View:Navigation']
        : ['View:Navigation', 'Delete:Navigation']);
    $templates->shouldReceive('developerToolPermissions')->andReturn([]);
    app()->instance(RoleTemplatePermissions::class, $templates);

    EmbeddedUserQuestions::register();
});

afterEach(function (): void {
    Relation::morphMap($this->morphMap, false);
    config(['capell.install.mode' => 'standalone']);
});

/** @param  class-string<Model>  $model */
function savedHostUser(string $model): Model
{
    return $model::query()->create(['name' => 'Host person', 'email' => fake()->unique()->safeEmail(), 'password' => 'not-used']);
}

/** Calls the method as an extension does, without knowing whether the host's model has it. */
function ask(Model $user, string $method, mixed ...$arguments): mixed
{
    return $user->{$method}(...$arguments);
}

it('answers what an extension asks a stock User model from the role held on the site in use', function (): void {
    [$site, $other] = Site::factory()->count(2)->create()->all();
    $user = savedHostUser(StockHostUser::class);
    resolve(UserAccess::class)->assignOnSite($user, $site, RoleTemplate::Author->value);

    $answers = static fn (): array => [
        ask($user, 'checkPermissionTo', 'View:Navigation'),
        ask($user, 'hasPermissionTo', 'Delete:Navigation'),
        ask($user, 'hasAnyPermission', ['Delete:Navigation', 'View:Navigation']),
        ask($user, 'hasAnyPermission', 'Delete:Navigation'),
        ask($user, 'hasRole', 'author'),
        ask($user, 'hasAnyRole', ['editor', RoleTemplate::Administrator]),
        ask($user, 'getAssignedSiteIds')->all(),
    ];

    expect(PermissionTeamContext::run($site->getKey(), $answers))->toBe([true, false, true, false, true, false, [$site->getKey()]])
        ->and(PermissionTeamContext::run($other->getKey(), $answers))->toBe([false, false, false, false, false, false, []])
        ->and(ask($user, 'hasPermissionForSite', $site, 'View:Navigation'))->toBeTrue()
        ->and(ask($user, 'hasPermissionForSite', $other, 'View:Navigation'))->toBeFalse()
        ->and(ask($user, 'getAllAssignedSiteIds')->all())->toBe([$site->getKey()])
        ->and(ask($user, 'isGlobalAdmin'))->toBeFalse();
});

it('leaves a method or a query scope of the host alone', function (): void {
    $user = savedHostUser(ScopedHostUser::class);

    expect(ask($user, 'checkPermissionTo', 'View:Navigation'))->toBe('the host answered View:Navigation')
        ->and(ScopedHostUser::query()->hasRole('Host person')->count())->toBe(1)
        ->and(ScopedHostUser::query()->hasRole('Somebody else')->count())->toBe(0);
});

it('answers only for a saved person in an embedded install', function (): void {
    expect(static fn (): mixed => ask(Site::factory()->createOne(), 'checkPermissionTo', 'View:Navigation'))->toThrow(BadMethodCallException::class)
        ->and(static fn (): mixed => ask(new StockHostUser, 'checkPermissionTo', 'View:Navigation'))->toThrow(BadMethodCallException::class);

    $user = savedHostUser(StockHostUser::class);
    config(['capell.install.mode' => 'standalone']);

    expect(static fn (): mixed => ask($user, 'checkPermissionTo', 'View:Navigation'))->toThrow(BadMethodCallException::class);
});
