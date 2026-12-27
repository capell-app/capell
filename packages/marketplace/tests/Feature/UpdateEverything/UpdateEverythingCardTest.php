<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\UpgradePage;
use Capell\Marketplace\Enums\MarketplaceReadinessStatus;
use Capell\Marketplace\Enums\UpdateEverythingCopy;
use Capell\Marketplace\Enums\UpdateEverythingStage;
use Capell\Marketplace\Enums\UpdateEverythingStatus;
use Capell\Marketplace\Filament\Livewire\UpdateEverythingCard;
use Capell\Marketplace\Http\Controllers\UpdateEverythingProgressController;
use Capell\Marketplace\Jobs\UpdateEverythingJob;
use Capell\Marketplace\Tests\Support\UpdateEverythingSite;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Support\Facades\FilamentView;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\get;

use Symfony\Component\HttpKernel\Exception\HttpException;

uses(CreatesAdminUser::class);

const UPDATE_COMMAND = "composer update 'capell-app/*' --with-all-dependencies && php artisan capell:upgrade --force";

beforeEach(function (): void {
    Queue::fake();
    $this->site = new UpdateEverythingSite;
    $this->owner = $this->site->signInOwner();
});

afterEach(function (): void {
    app()->maintenanceMode()->deactivate();
    $this->site->remove();
});

function updateCard(): Testable
{
    return Livewire::test(UpdateEverythingCard::class, ['command' => UPDATE_COMMAND]);
}

function updateText(string $key, array $replace = []): string
{
    return (string) __('capell-marketplace::update_everything.' . $key, $replace);
}

it('shows the button where the site can do it, and the command with the reason where it cannot', function (): void {
    updateCard()
        ->assertSeeHtml('wire:click="look"')
        ->assertSee(UPDATE_COMMAND);

    $this->site->readiness('queue_worker', MarketplaceReadinessStatus::Warn);

    updateCard()
        ->assertDontSeeHtml('wire:click="look"')
        ->assertSee(updateText('obstacles.queue_worker'))
        ->assertSee(UPDATE_COMMAND);
});

it('takes the place of the command on the Upgrade page only for people who may run upgrades', function (): void {
    $data = ['command' => UPDATE_COMMAND, 'hasUpdates' => true];

    expect(FilamentView::renderHook(UpgradePage::UPDATE_EVERYTHING_HOOK, data: $data)->toHtml())->toContain('data-update-everything-state="idle"')
        ->and(trim(FilamentView::renderHook(UpgradePage::UPDATE_EVERYTHING_HOOK, data: [...$data, 'hasUpdates' => false])->toHtml()))->toBe('');

    test()->actingAsUser();

    expect(trim(FilamentView::renderHook(UpgradePage::UPDATE_EVERYTHING_HOOK, data: $data)->toHtml()))->toBe('');
});

it('lists what changes, what does not fit and what cannot be undone before anything starts', function (): void {
    $this->site->stored(UpdateEverythingStatus::Ready, [
        'changes' => [
            ['name' => 'capell-app/core', 'from' => 'v1.0.99', 'to' => 'v2.0.0'],
            ['name' => 'acme/helper', 'from' => '1.0.0', 'to' => '1.1.0'],
        ],
        'heldBack' => [['name' => 'acme/reports', 'stays' => '1.0.0', 'exists' => '1.2.0']],
    ]);

    updateCard()
        ->assertSee('capell-app/core')
        ->assertSee(updateText('change_moved', ['from' => 'v1.0.99', 'to' => 'v2.0.0']))
        ->assertSee(updateText('held_back', ['name' => 'acme/reports', 'stays' => '1.0.0', 'exists' => '1.2.0']))
        ->assertSee(updateText('no_way_back_body'))
        ->assertSee(updateText('new_major', ['names' => 'capell-app/core']))
        ->call('start', 'the-run')
        ->assertHasErrors('hasCopy');

    Queue::assertNothingPushed();
});

it('starts after the tick and lets this person into the closed site', function (): void {
    $this->site->stored(UpdateEverythingStatus::Ready);

    updateCard()->set('hasCopy', true)->call('start', 'the-run')->assertHasNoErrors();

    $cookie = Cookie::queued('laravel_maintenance');

    expect($this->site->run()->status)->toBe(UpdateEverythingStatus::Queued)
        ->and($cookie)->not->toBeNull()
        ->and(MaintenanceModeBypassCookie::isValid((string) $cookie?->getValue(), (string) $this->site->run()->secret))->toBeTrue();
    Queue::assertPushed(UpdateEverythingJob::class, 1);
});

it('says where the copy is and which command to run when the site had to stay closed', function (): void {
    app()->maintenanceMode()->activate([]);
    $this->site->stored(UpdateEverythingStatus::Closed, [
        'copy' => UpdateEverythingCopy::Automatic,
        'stage' => UpdateEverythingStage::Upgrade,
        'databaseChanged' => true,
        'copyLocation' => '/site/storage/copy.sqlite',
        'reason' => 'upgrade_failed',
        'command' => 'php artisan capell:update-everything --continue',
    ]);

    updateCard()
        ->assertSee(updateText('failures.upgrade_failed'))
        ->assertSee('/site/storage/copy.sqlite')
        ->assertSee('php artisan capell:update-everything --continue')
        ->assertDontSeeHtml('wire:click="clear"')
        ->call('again')
        ->assertSee(updateText('again_soon'));

    expect($this->site->run()->continueRequested)->toBeTrue();
});

it('says what to do when the same fault comes back, and how to get in after the cookie has run out', function (): void {
    app()->maintenanceMode()->activate(['secret' => 'the-secret']);
    $this->site->stored(UpdateEverythingStatus::Closed, [
        'stage' => UpdateEverythingStage::Upgrade,
        'databaseChanged' => true,
        'reason' => 'upgrade_failed',
        'command' => 'php artisan capell:update-everything --continue',
    ]);

    updateCard()
        ->assertSee(updateText('same_again'))
        ->assertSee(updateText('way_in', ['address' => url('the-secret')]));

    // Closed by somebody else, with another secret or none.
    app()->maintenanceMode()->activate([]);

    updateCard()->assertDontSee(url('the-secret'));
});

it('says before the command that it closes a site which somebody has opened', function (): void {
    $this->site->stored(UpdateEverythingStatus::Closed, [
        'stage' => UpdateEverythingStage::Upgrade,
        'databaseChanged' => true,
        'continueRequested' => true,
        'reason' => 'upgrade_failed',
        'command' => 'php artisan capell:update-everything --continue',
    ]);

    updateCard()
        ->assertSee(updateText('command_opened'))
        ->assertDontSee(updateText('again_soon'))
        ->assertDontSee(updateText('same_again'))
        ->assertSeeHtml('wire:click="clear"');
});

it('offers another try when the old versions could not be put back', function (): void {
    app()->maintenanceMode()->activate([]);
    $this->site->stored(UpdateEverythingStatus::Closed, [
        'stage' => UpdateEverythingStage::Composer,
        'reason' => 'could_not_go_back',
        'command' => 'composer install && php artisan up',
    ]);

    updateCard()
        ->assertSee(updateText('command_back'))
        ->assertSee('composer install && php artisan up')
        ->assertSeeHtml('wire:click="again"')
        ->call('again')
        ->assertSee(updateText('again_soon'));

    expect($this->site->run()->continueRequested)->toBeTrue();
});

it('says that the site is open once somebody has put the old versions back on the server', function (): void {
    $this->site->stored(UpdateEverythingStatus::Closed, [
        'stage' => UpdateEverythingStage::Composer,
        'reason' => 'could_not_go_back',
        'command' => 'composer install && php artisan up',
    ]);

    updateCard()
        ->assertSee(updateText('opened_title'))
        ->assertSee(updateText('opened_body'))
        ->assertDontSee(updateText('closed_title'))
        ->assertDontSee(updateText('closed_body'))
        ->assertDontSee('composer install && php artisan up')
        ->assertSeeHtml('wire:click="clear"');
});

it('gives the progress to people with the right only, and never a secret', function (): void {
    $this->site->stored(UpdateEverythingStatus::Running, ['stage' => UpdateEverythingStage::Composer, 'detail' => 'inner words']);
    $address = route('capell-marketplace.update-everything.progress');

    get($address)
        ->assertOk()
        ->assertJsonPath('active', true)
        ->assertJsonPath('steps.0.state', 'done')
        ->assertJsonPath('steps.2.state', 'now')
        ->assertDontSee('the-secret')
        ->assertDontSee('inner words');

    test()->actingAsUser();

    get($address)->assertForbidden();

    // Somebody the panel lets in without the right to run upgrades.
    $request = Request::create($address);
    $request->setUserResolver(static fn (): mixed => test()->createUser());

    expect(static fn (): mixed => app()->call(new UpdateEverythingProgressController, ['request' => $request]))
        ->toThrow(HttpException::class);
});

it('looks for a stopped update every minute, also while the site is closed', function (): void {
    $event = collect(resolve(Schedule::class)->events())
        ->sole(static fn (Event $event): bool => str_contains((string) $event->command, 'capell:update-everything'));

    expect($event->expression)->toBe('* * * * *')
        ->and($event->evenInMaintenanceMode)->toBeTrue()
        ->and($event->filtersPass(app()))->toBeFalse();

    $this->site->stored(UpdateEverythingStatus::Running);

    expect($event->filtersPass(app()))->toBeTrue();
});

it('has every text in German too', function (): void {
    $english = Arr::dot(require dirname(__DIR__, 3) . '/resources/lang/en/update_everything.php');
    $german = Arr::dot(require dirname(__DIR__, 3) . '/resources/lang/de/update_everything.php');

    expect(array_keys($german))->toBe(array_keys($english));

    foreach ($english as $key => $text) {
        preg_match_all('/:[a-z]+/', (string) $text, $names);
        preg_match_all('/:[a-z]+/', $german[$key], $germanNames);
        sort($names[0]);
        sort($germanNames[0]);

        expect($germanNames[0])->toBe($names[0], $key);
    }
});

it('has words for every step, state, reason and note', function (): void {
    $words = Arr::dot(require dirname(__DIR__, 3) . '/resources/lang/en/update_everything.php');
    $source = file_get_contents(dirname(__DIR__, 3) . '/src/Actions/UpdateEverything/RunUpdateEverythingAction.php')
        . file_get_contents(dirname(__DIR__, 3) . '/src/Actions/UpdateEverything/LookUpdateEverythingAction.php');
    $card = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/views/update-everything/card.blade.php');

    preg_match_all("/(?:UpdateEverythingFailedException(?:::class, |\()|reason = |Status::\w+, )'([a-z_]+)'/", $source, $reasons);
    preg_match_all("/notes\[\] = '([a-z_]+)'/", $source, $notes);
    preg_match_all("/\\\$text\('([a-z_]*[a-z])'/", $card, $literal);

    $needed = [
        ...array_map(static fn (UpdateEverythingStage $stage): string => 'stages.' . $stage->value, UpdateEverythingStage::cases()),
        ...array_map(static fn (string $state): string => $state . '_title', ['looking', 'ready', 'refused', 'working', 'unanswered', 'succeeded', 'went_back', 'closed']),
        ...array_map(static fn (string $state): string => $state . '_body', ['looking', 'ready', 'refused', 'working', 'unanswered', 'succeeded', 'went_back', 'closed']),
        ...array_map(static fn (string $reason): string => 'failures.' . $reason, ['unknown', ...$reasons[1]]),
        ...array_map(static fn (string $note): string => 'notes.' . $note, $notes[1]),
        ...array_map(static fn (UpdateEverythingCopy $copy): string => 'copy_' . $copy->value, UpdateEverythingCopy::cases()),
        ...$literal[1],
    ];

    expect(count($reasons[1]))->toBeGreaterThan(8)
        ->and($notes[1])->not->toBe([])
        ->and(array_values(array_diff($needed, array_keys($words))))->toBe([]);
});

it('puts a button there that names the list the person read', function (): void {
    $this->site->stored(UpdateEverythingStatus::Ready);

    Livewire::test(UpdateEverythingCard::class, ['command' => 'composer update'])
        ->assertSeeHtml('wire:click="start(\'the-run\')"')
        ->assertDontSeeHtml('@js');
});

it('says nothing about a quiet queue worker once the site is up to date', function (): void {
    $this->site->stored(UpdateEverythingStatus::Succeeded);
    $this->site->readiness('queue_worker', MarketplaceReadinessStatus::Warn);

    updateCard()
        ->assertSee(updateText('succeeded_title'))
        ->assertDontSee(updateText('obstacles.queue_worker'));
});

it('takes every word from its own file, which exists in German', function (): void {
    expect((string) file_get_contents(dirname(__DIR__, 3) . '/resources/views/update-everything/card.blade.php'))
        ->not->toContain('capell-admin::generic');
});
