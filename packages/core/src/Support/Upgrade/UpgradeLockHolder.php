<?php

declare(strict_types=1);

namespace Capell\Core\Support\Upgrade;

use Capell\Core\Enums\Upgrade\UpgradeLockState;
use Carbon\CarbonImmutable;

final readonly class UpgradeLockHolder
{
    /** The option of capell:upgrade that lets go of a lock this server cannot judge. */
    public const string FREE_COMMAND = 'php artisan capell:upgrade --free-lock=';

    private const int ID_LENGTH = 8;

    public function __construct(
        public string $token,
        public ?string $host,
        public ?int $process,
        public CarbonImmutable $since,
        public CarbonImmutable $until,
        public UpgradeLockState $state,
    ) {}

    public function id(): string
    {
        return substr($this->token, 0, self::ID_LENGTH);
    }

    /** Only what nobody can look at ends by time. An upgrade that is seen to work keeps the lock as long as it works. */
    public function isHolding(): bool
    {
        return match ($this->state) {
            UpgradeLockState::Running, UpgradeLockState::DatabaseBusy => true,
            UpgradeLockState::Stopped => false,
            UpgradeLockState::Unknown => $this->until->isFuture(),
        };
    }

    /** Who holds it, since when, and what to do now. */
    public function message(): string
    {
        return match ($this->state) {
            UpgradeLockState::Running => (string) __('capell-core::upgrade.lock.running', $this->words()),
            UpgradeLockState::DatabaseBusy => (string) __('capell-core::upgrade.lock.database_busy', $this->words()),
            UpgradeLockState::Stopped => $this->stoppedMessage(),
            UpgradeLockState::Unknown => (string) __('capell-core::upgrade.lock.unknown', $this->words()),
        };
    }

    /** For the upgrade that takes its place. */
    public function stoppedMessage(): string
    {
        return (string) __('capell-core::upgrade.lock.stopped', $this->words());
    }

    /** For the person who said that it is gone. */
    public function freedMessage(): string
    {
        return (string) __('capell-core::upgrade.lock.freed', $this->words());
    }

    /** @return array<string, string> */
    private function words(): array
    {
        return [
            'holder' => $this->name(),
            'since' => $this->time($this->since),
            'until' => $this->time($this->until),
            'file' => UpgradeProcessProof::path($this->token),
            'command' => self::FREE_COMMAND . $this->id(),
        ];
    }

    private function name(): string
    {
        $host = $this->host ?? (string) __('capell-core::upgrade.lock.nameless_server');

        return $this->process === null
            ? (string) __('capell-core::upgrade.lock.on_server', ['host' => $host])
            : (string) __('capell-core::upgrade.lock.process_on_server', ['process' => $this->process, 'host' => $host]);
    }

    private function time(CarbonImmutable $time): string
    {
        return $time->format('Y-m-d H:i T');
    }
}
