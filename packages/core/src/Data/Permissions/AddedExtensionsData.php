<?php

declare(strict_types=1);

namespace Capell\Core\Data\Permissions;

use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use DateTimeInterface;
use InvalidArgumentException;
use Spatie\LaravelData\Data;

/**
 * The extensions one install adds, each with the moment its install began. The permission sync that follows gives
 * default permissions for these alone, and only for a permission the site did not hold before that moment.
 */
final class AddedExtensionsData extends Data
{
    /** @param array<string, int> $startedAt package name => Unix time its install began */
    public function __construct(public array $startedAt = []) {}

    /**
     * Call this before the install starts. A bundle brings the members the site does not have yet.
     *
     * @param  iterable<PackageData>  $packages
     */
    public static function before(iterable $packages): self
    {
        $startedAt = [];

        foreach ($packages as $package) {
            self::add($package, $startedAt);
        }

        return new self($startedAt);
    }

    /** @param list<string> $options values of `--added`, as package:time */
    public static function fromOptions(array $options): self
    {
        $startedAt = [];

        foreach ($options as $option) {
            if (preg_match('/^([^:\s]+):(\d+)$/', $option, $matches) !== 1) {
                throw new InvalidArgumentException(sprintf('Give --added as package:time, not "%s".', $option));
            }

            $startedAt[$matches[1]] = (int) $matches[2];
        }

        return new self($startedAt);
    }

    /** @return list<string> */
    public function toOptions(): array
    {
        return array_map(
            static fn (string $name, int $time): string => sprintf('--added=%s:%d', $name, $time),
            array_keys($this->startedAt),
            array_values($this->startedAt),
        );
    }

    public function has(string $package): bool
    {
        return array_key_exists($package, $this->startedAt);
    }

    /**
     * The permissions the site's other extensions declare. They stay with those extensions, recorded or not.
     *
     * @param  array<string, PermissionSetData>  $declared  package name => permissions, in package order
     * @return array<string, string> permission => package
     */
    public function ownedByOthers(array $declared): array
    {
        $owners = [];

        foreach ($declared as $package => $set) {
            if (! $this->has($package)) {
                $owners += array_fill_keys($set->keys(), $package);
            }
        }

        return $owners;
    }

    /** Whether the site held a permission of this extension before its install began. An undated one counts as held. */
    public function heldBefore(string $package, mixed $createdAt): bool
    {
        return ! $createdAt instanceof DateTimeInterface || $createdAt->getTimestamp() < $this->startedAt[$package];
    }

    /** @param array<string, int> $startedAt */
    private static function add(PackageData $package, array &$startedAt): void
    {
        if (array_key_exists($package->name, $startedAt)) {
            return;
        }

        // An install that stopped before its last step began when the extension was recorded, not when it is finished.
        $installedAt = InstallPackageAction::activationPending($package)
            ? CapellExtension::query()->where('composer_name', $package->name)->first()?->installed_at
            : null;
        $startedAt[$package->name] = $installedAt instanceof DateTimeInterface ? $installedAt->getTimestamp() : now()->getTimestamp();

        if ($package->getKind() !== 'bundle') {
            return;
        }

        foreach ($package->getRequirements() as $name) {
            if (! CapellCore::hasPackage($name)) {
                continue;
            }

            $member = CapellCore::getPackage($name);

            if (! $member->isInstalled() || InstallPackageAction::activationPending($member)) {
                self::add($member, $startedAt);
            }
        }
    }
}
