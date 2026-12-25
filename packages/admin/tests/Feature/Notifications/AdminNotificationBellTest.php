<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\CapellDashboard;
use Capell\Admin\Support\Notifications\NotificationBell;
use Capell\Core\Actions\Notifications\StoreNotificationDataAsJsonAction;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Fixtures\Models\UserWithoutNotifications;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Facades\Filament;
use Filament\Livewire\DatabaseNotifications;
use Filament\Notifications\Notification;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Once;
use Livewire\Livewire;

use function Pest\Laravel\get;

uses(CreatesAdminUser::class);

/** The table Laravel's notifications:table migration creates, which capell:install adds to an app. */
function createNotificationsTable(string $data = 'text'): void
{
    Schema::create('notifications', function (Blueprint $table) use ($data): void {
        $table->uuid('id')->primary();
        $table->string('type');
        $table->morphs('notifiable');
        $table->addColumn($data, 'data');
        $table->timestamp('read_at')->nullable();
        $table->timestamps();
    });
    // What Capell does after migrations: PostgreSQL can read inside the data only as JSON.
    StoreNotificationDataAsJsonAction::run();
}

it('shows the notification bell in the admin, with a package alert sent to the admin', function (): void {
    createNotificationsTable();
    test()->actingAsAdmin();
    Site::factory()->createOne();

    $admin = auth()->user();
    throw_unless($admin instanceof User, RuntimeException::class, 'Expected a signed-in admin.');

    Notification::make()->title('The site sent a new kind of message')->sendToDatabase($admin);

    $html = (string) get(CapellDashboard::getUrl())->assertOk()->getContent();

    expect($html)->toContain('database-notifications');

    // Opening the bell lists the alert.
    Livewire::test(DatabaseNotifications::class)
        ->set('isOpen', true)
        ->assertSee('The site sent a new kind of message');
});

it('keeps the admin working with no bell when the app has no notifications table', function (): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();

    expect(Schema::hasTable('notifications'))->toBeFalse();

    $html = (string) get(CapellDashboard::getUrl())->assertOk()->getContent();

    expect($html)->not->toContain('database-notifications');
});

it('keeps the admin working with no bell when the bell could not read the notifications', function (Closure $prepare): void {
    test()->actingAsAdmin();
    Site::factory()->createOne();
    $prepare();

    $html = (string) get(CapellDashboard::getUrl())->assertOk()->getContent();

    expect($html)->not->toContain('database-notifications');
})->with([
    "the application's own notifications table" => [function (): void {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->string('message');
        });
    }],
    'data that is not text or JSON' => [function (): void {
        createNotificationsTable();
        Schema::table('notifications', fn (Blueprint $table) => $table->dropColumn('data'));
        Schema::table('notifications', fn (Blueprint $table) => $table->unsignedInteger('data')->default(0));
    }],
    'people without notifications' => [function (): void {
        createNotificationsTable();
        config(['auth.providers.users.model' => UserWithoutNotifications::class]);
        Gate::policy(UserWithoutNotifications::class, Gate::getPolicyFor(User::class)::class);
        test()->actingAs(UserWithoutNotifications::query()->findOrFail(auth()->id()));
    }],
]);

it('reads the table once, and again after a migration', function (): void {
    createNotificationsTable(data: 'json');
    test()->actingAs(User::factory()->createOne());

    // Every database asks for a table's columns in its own words, so the words are taken from this one.
    DB::enableQueryLog();
    Schema::getColumns('notifications');
    $look = DB::getQueryLog()[0]['query'];

    // What each full page of the admin asks its panel, without the rest of the page.
    $open = function () use ($look): array {
        Once::flush();
        DB::flushQueryLog();

        return [
            'bell' => Filament::getPanel('admin')?->hasDatabaseNotifications(),
            'looks' => collect(DB::getQueryLog())->where('query', $look)->count(),
        ];
    };

    expect($open())->toBe(['bell' => true, 'looks' => 1])
        ->and($open())->toBe(['bell' => true, 'looks' => 0]);

    Schema::drop('notifications');
    event(new MigrationsEnded('up'));

    expect($open())->toBe(['bell' => false, 'looks' => 1]);
});

it('leaves the bell out a few minutes after somebody removes the table by hand', function (): void {
    createNotificationsTable();
    test()->actingAsAdmin();
    Site::factory()->createOne();

    get(CapellDashboard::getUrl())->assertOk()->assertSee('database-notifications', false);

    // No migration runs, so nothing says that the table has gone.
    Schema::drop('notifications');
    Once::flush();
    Date::setTestNow(now()->addMinutes(6));

    get(CapellDashboard::getUrl())->assertOk()->assertDontSee('database-notifications', false);
});

it('shows the bell on PostgreSQL only when the data is stored as JSON', function (string $driver, string $type, bool $works): void {
    $columns = array_map(
        static fn (string $name): array => ['name' => $name, 'type_name' => $name === 'data' ? $type : 'varchar'],
        ['id', 'type', 'notifiable_type', 'notifiable_id', 'data', 'read_at', 'created_at', 'updated_at'],
    );
    $connection = Mockery::mock(Connection::class);
    $connection->allows(['getName' => 'main', 'getDatabaseName' => 'app', 'getTablePrefix' => '', 'getDriverName' => $driver]);
    $connection->allows('getSchemaBuilder->getColumns')->andReturn($columns);
    $notification = Mockery::mock(DatabaseNotification::class);
    $notification->allows(['getConnection' => $connection, 'getTable' => 'notifications']);

    $relation = Mockery::mock(MorphMany::class);
    $relation->allows('getRelated')->andReturn($notification);
    $person = Mockery::mock(User::class);
    $person->allows('notifications')->andReturn($relation);

    expect(NotificationBell::worksFor($person))->toBe($works);
})->with([
    ['pgsql', 'text', false],
    ['pgsql', 'jsonb', true],
    ['pgsql', 'json', true],
    ['sqlite', 'text', true],
    ['mariadb', 'longtext', true],
]);
