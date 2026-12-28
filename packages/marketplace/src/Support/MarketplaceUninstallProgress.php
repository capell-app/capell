<?php

declare(strict_types=1);

namespace Capell\Marketplace\Support;

use Capell\Core\Enums\ExtensionDataDeletionEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Capell\Marketplace\Data\MarketplaceUninstallOptionsData;
use Capell\Marketplace\Enums\MarketplaceInstallIntentStatus;
use Capell\Marketplace\Enums\MarketplaceOperationType;
use Capell\Marketplace\Models\MarketplaceInstallAttempt;
use Illuminate\Database\Eloquent\Builder;

/**
 * What an uninstall has already done to each of its extensions, and the sentences that say so.
 *
 * It is kept on the attempt and written down before and after each step, so that the job, a retry, the notification and
 * a page somebody opens after the worker was killed all read the same thing.
 */
final class MarketplaceUninstallProgress
{
    private const string CONTEXT_KEY = 'uninstall_teardown';

    /** The uninstall began. Nothing says yet whether the extension is off. */
    private const string STARTED = 'started';

    /** It stopped, and the extension is still installed with its data. */
    private const string STILL_INSTALLED = 'still_installed';

    /** Off, and nobody asked for its data to be deleted. */
    private const string SWITCHED_OFF = 'switched_off';

    /** Its data should go, but it brings no step for that. */
    private const string DATA_LEFT = 'data_left';

    /** Its data was being deleted, and nothing says how far that came. */
    private const string PART_WAY = 'part_way';

    private const string DATA_DELETED = 'data_deleted';

    /** @param array<string, string> $states */
    private function __construct(
        private readonly MarketplaceInstallAttempt $attempt,
        private array $states,
    ) {}

    public static function of(MarketplaceInstallAttempt $attempt): self
    {
        $stored = $attempt->context[self::CONTEXT_KEY] ?? null;
        $states = [];

        foreach (is_array($stored) ? $stored : [] as $packageName => $state) {
            if (is_string($packageName) && is_string($state)) {
                $states[$packageName] = $state;
            }
        }

        return new self($attempt, $states);
    }

    /** What to show for an uninstall that is still running, or null when there is nothing to say yet. */
    public static function runningNote(MarketplaceInstallAttempt $attempt): ?string
    {
        if ($attempt->operation !== MarketplaceOperationType::Uninstall
            || ! in_array($attempt->status, [MarketplaceInstallIntentStatus::Running, MarketplaceInstallIntentStatus::CancelRequested], true)) {
            return null;
        }

        $progress = self::of($attempt);

        return $progress->isEmpty()
            ? null
            : $progress->whatHappened() . ' ' . __('capell-marketplace::marketplace.operations.uninstall_not_finished');
    }

    public function isEmpty(): bool
    {
        return $this->states === [];
    }

    public function start(string $packageName): void
    {
        $this->write([...$this->states, $packageName => self::STARTED]);
    }

    public function recordData(string $packageName, ExtensionDataDeletionEnum $outcome): void
    {
        $this->write([...$this->states, $packageName => match ($outcome) {
            ExtensionDataDeletionEnum::Started => self::PART_WAY,
            ExtensionDataDeletionEnum::Deleted, ExtensionDataDeletionEnum::DeletedEarlier => self::DATA_DELETED,
            ExtensionDataDeletionEnum::NoStep => self::DATA_LEFT,
        }]);
    }

    /** The step for this extension came to its end, or stopped with an error. What is known of its data stands. */
    public function settle(string $packageName): void
    {
        if (($this->states[$packageName] ?? null) !== self::STARTED) {
            return;
        }

        $this->write([
            ...$this->states,
            $packageName => CapellCore::isPackageInstalled($packageName) ? self::STILL_INSTALLED : self::SWITCHED_OFF,
        ]);
    }

    /** The uninstall of this extension was refused before anything happened to it. */
    public function forget(string $packageName): void
    {
        $states = $this->states;
        unset($states[$packageName]);

        $this->write($states);
    }

    /** Whether something happened that putting the package files back does not undo. */
    public function outlivesRollback(): bool
    {
        return $this->states !== [];
    }

    /** Whether an extension is off or lost data, however far the uninstall came. */
    public function changedAnExtension(): bool
    {
        return array_diff($this->states, [self::STILL_INSTALLED]) !== [];
    }

    public function deletedAllData(): bool
    {
        return array_all($this->packageNames(), fn (string $packageName): bool => ! (($this->states[$packageName] ?? null) !== self::DATA_DELETED));
    }

    public function deletedSomeData(): bool
    {
        return array_intersect($this->states, [self::PART_WAY, self::DATA_DELETED]) !== [];
    }

    /**
     * Whether the same uninstall may simply run again.
     *
     * Not once an extension is off or lost data: the run would be refused, or delete a second time. Not for data of an
     * extension that was off before either: the Delete button asks first. And not after somebody installed the extension
     * again, because its data is new.
     */
    public function mayRunAgain(): bool
    {
        $options = $this->options();

        return ! $this->changedAnExtension()
            && ($options->runLifecycle || ! $options->deleteData)
            && $this->installedSince() === null;
    }

    /** The first extension that was installed again after this uninstall was asked for. */
    public function installedSince(): ?string
    {
        $runLifecycle = $this->options()->runLifecycle;

        foreach ($this->packageNames() as $packageName) {
            if (! $runLifecycle && CapellCore::isPackageInstalled($packageName)) {
                return $packageName;
            }
        }

        if ($this->attempt->created_at === null) {
            return null;
        }

        $name = CapellExtension::query()
            ->whereIn('composer_name', $this->packageNames())
            ->where(fn (Builder $query): Builder => $query->where('installed_at', '>', $this->attempt->created_at))
            ->value('composer_name');

        return is_string($name) ? $name : null;
    }

    /** What is gone, what is not, worst first: the lists that show it cut it short. */
    public function whatHappened(): string
    {
        $untouched = $this->states === [] ? [] : array_values(array_diff($this->packageNames(), array_keys($this->states)));

        return implode(' ', array_filter([
            $this->sentence(self::DATA_DELETED, 'capell-marketplace::marketplace.operations.uninstall_data_gone'),
            $this->sentence(self::PART_WAY, 'capell-marketplace::marketplace.operations.uninstall_data_part_way'),
            $this->sentence(self::DATA_LEFT, 'capell-marketplace::marketplace.operations.uninstall_data_left'),
            $this->sentence(self::SWITCHED_OFF, 'capell-marketplace::marketplace.operations.uninstall_torn_down'),
            $this->sentence(self::STARTED, 'capell-marketplace::marketplace.operations.uninstall_started'),
            $this->sentence(self::STILL_INSTALLED, 'capell-marketplace::marketplace.operations.uninstall_still_installed'),
            $untouched === [] ? '' : (string) __('capell-marketplace::marketplace.operations.uninstall_untouched', ['packages' => implode(', ', $untouched)]),
        ]));
    }

    /** What to do after a failure that left the package files on this site. */
    public function nextStep(string $error): string
    {
        $off = array_keys(array_diff($this->states, [self::STILL_INSTALLED]));

        return match (true) {
            in_array(self::PART_WAY, $this->states, true) => (string) __('capell-marketplace::marketplace.operations.uninstall_next_step_part_way', ['error' => $error]),
            $off === [] => (string) __('capell-marketplace::marketplace.operations.uninstall_next_step_still_installed', ['error' => $error]),
            // The Delete button deletes the data as well, which this person chose to keep.
            ! $this->options()->deleteData => (string) __('capell-marketplace::marketplace.operations.uninstall_next_step_data_kept', [
                'command' => 'composer remove ' . implode(' ', $off),
                'error' => $error,
            ]),
            default => (string) __('capell-marketplace::marketplace.operations.uninstall_next_step', ['error' => $error]),
        };
    }

    /** Somebody who kept the data has to know that the button which looks like the way to finish deletes it. */
    public function keptDataWarning(): string
    {
        $options = $this->options();

        return $options->deleteData || ! $options->runLifecycle
            ? ''
            : (string) __('capell-marketplace::marketplace.operations.uninstall_delete_takes_data');
    }

    private function sentence(string $state, string $translationKey): string
    {
        $packageNames = array_keys($this->states, $state, true);

        return $packageNames === [] ? '' : (string) __($translationKey, ['packages' => implode(', ', $packageNames)]);
    }

    private function options(): MarketplaceUninstallOptionsData
    {
        return MarketplaceUninstallOptionsData::fromPayload($this->attempt->uninstall_options);
    }

    /** @return list<string> */
    private function packageNames(): array
    {
        $packageNames = $this->options()->packageNames;

        return $packageNames !== [] ? $packageNames : [$this->attempt->composer_name];
    }

    /** @param array<string, string> $states */
    private function write(array $states): void
    {
        if ($states === $this->states) {
            return;
        }

        $this->states = $states;
        $this->attempt->forceFill(['context' => [...($this->attempt->context ?? []), self::CONTEXT_KEY => $states]])->save();
    }
}
