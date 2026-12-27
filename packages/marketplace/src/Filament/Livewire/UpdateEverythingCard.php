<?php

declare(strict_types=1);

namespace Capell\Marketplace\Filament\Livewire;

use Capell\Marketplace\Actions\UpdateEverything\ClearUpdateEverythingAction;
use Capell\Marketplace\Actions\UpdateEverything\ListUpdateEverythingObstaclesAction;
use Capell\Marketplace\Actions\UpdateEverything\LookUpdateEverythingAction;
use Capell\Marketplace\Actions\UpdateEverything\RequestUpdateEverythingContinuationAction;
use Capell\Marketplace\Actions\UpdateEverything\StartUpdateEverythingAction;
use Capell\Marketplace\Data\UpdateEverythingRunData;
use Capell\Marketplace\Enums\UpdateEverythingStatus;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingComposer;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingProgress;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingRight;
use Capell\Marketplace\Support\UpdateEverything\UpdateEverythingStore;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;
use Illuminate\Support\Facades\Cookie;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** The box Update everything on the Upgrade page. */
final class UpdateEverythingCard extends Component
{
    #[Locked]
    public string $command = '';

    public bool $hasCopy = false;

    /** Whether the page has anything to say here, so that the command alone stays where the person may not press it. */
    public static function canView(): bool
    {
        return UpdateEverythingRight::has(auth()->user());
    }

    public function mount(string $command): void
    {
        $this->command = $command;
    }

    public function look(): void
    {
        $this->tellWhenRefused(LookUpdateEverythingAction::run($this->person()));
    }

    public function start(string $runId): void
    {
        $secret = StartUpdateEverythingAction::run($this->person(), $runId, $this->hasCopy);
        $this->tellWhenRefused($secret !== null);

        if ($secret === null) {
            return;
        }

        // Lets this person see the admin while the site is closed. Laravel reads this one cookie unencrypted.
        EncryptCookies::except('laravel_maintenance');
        Cookie::queue(MaintenanceModeBypassCookie::create($secret));
    }

    public function again(): void
    {
        $this->tellWhenRefused(RequestUpdateEverythingContinuationAction::run($this->person()));
    }

    public function clear(): void
    {
        $this->tellWhenRefused(ClearUpdateEverythingAction::run($this->person()));
        $this->hasCopy = false;
    }

    public function render(UpdateEverythingStore $store, UpdateEverythingProgress $progress, UpdateEverythingComposer $composer): View
    {
        UpdateEverythingRight::assert(auth()->user());

        $run = $store->read();
        $status = $run?->status;
        $named = $composer->packages();
        $changes = collect($run instanceof UpdateEverythingRunData ? $run->changes : []);
        $isNamed = static fn (array $change): bool => str_starts_with($change['name'], 'capell-app/') || in_array($change['name'], $named, true);

        return view('capell-marketplace::update-everything.card', [
            'run' => $run,
            'state' => match (true) {
                ! $run instanceof UpdateEverythingRunData => 'idle',
                $status === UpdateEverythingStatus::Running => 'working',
                $status?->isActive() === true && $store->hasStopped($run) => 'unanswered',
                $status === UpdateEverythingStatus::Looking => 'looking',
                $status === UpdateEverythingStatus::Queued => 'working',
                default => $run->status->value,
            },
            // Asked only where the answer decides what is shown.
            'obstacles' => $status?->isActive() === true || in_array($status, [UpdateEverythingStatus::Closed, UpdateEverythingStatus::Succeeded], true) ? [] : ListUpdateEverythingObstaclesAction::run(),
            'progress' => $progress->describe($run),
            'progressUrl' => route('capell-marketplace.update-everything.progress'),
            'changes' => $changes->filter($isNamed)->values()->all(),
            'otherChanges' => $changes->reject($isNamed)->values()->all(),
            'majorChanges' => $changes
                ->filter(static fn (array $change): bool => self::isNewMajor($change['from'], $change['to']))
                ->pluck('name')
                ->all(),
            'siteIsClosed' => app()->isDownForMaintenance(),
            'wayIn' => $status === UpdateEverythingStatus::Closed ? $this->wayIn($run->secret) : null,
        ]);
    }

    private static function isNewMajor(?string $from, ?string $to): bool
    {
        $major = static fn (?string $version): ?string => preg_match('/^v?(\d+)\./', (string) $version, $match) === 1 ? $match[1] : null;

        return $major($from) !== null && $major($to) !== null && $major($from) !== $major($to);
    }

    /** The address that lets a person into the closed site. The cookie from the start lasts twelve hours, a mended release can take longer. */
    private function wayIn(?string $secret): ?string
    {
        if ($secret === null || ! app()->isDownForMaintenance()) {
            return null;
        }

        return (app()->maintenanceMode()->data()['secret'] ?? null) === $secret ? url($secret) : null;
    }

    private function person(): Authenticatable
    {
        $user = auth()->user();
        abort_if($user === null, 403);

        return $user;
    }

    private function tellWhenRefused(bool $done): void
    {
        if ($done) {
            return;
        }

        Notification::make('update-everything-taken')
            ->warning()
            ->title((string) __('capell-marketplace::update_everything.taken_title'))
            ->body((string) __('capell-marketplace::update_everything.taken_body'))
            ->send();
    }
}
