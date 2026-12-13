<?php

declare(strict_types=1);

namespace Capell\Core\Data\Backup;

use Override;
use Spatie\LaravelData\Data;
use UnexpectedValueException;

/**
 * What a snapshot needs the application to look like: which code, extensions and migrations its database
 * belongs to, and a fingerprint of the key that encrypted its columns. Never the key itself.
 */
final class BackupApplicationStateData extends Data
{
    /**
     * @param  array<string, string>  $capellPackages  Composer name => version of every installed capell-app package
     * @param  array<string, string>  $extensions  Composer name => version of every enabled extension
     * @param  array{name: string, batch: int}|null  $migrationHead  The last migration that ran, or null when none is recorded
     */
    public function __construct(
        public ?string $composerLockSha256,
        public array $capellPackages,
        public array $extensions,
        public ?array $migrationHead,
        public ?string $appKeyFingerprint,
    ) {}

    /**
     * @param  array<string, mixed>  $state
     */
    public static function fromManifestArray(array $state): self
    {
        $lock = $state['composer_lock_sha256'] ?? null;
        $key = $state['app_key_fingerprint'] ?? null;
        $head = $state['migration_head'] ?? null;

        throw_if(($lock !== null && (! is_string($lock) || preg_match('/\A[a-f0-9]{64}\z/', $lock) !== 1))
            || ($key !== null && (! is_string($key) || preg_match('/\A[a-f0-9]{16}\z/', $key) !== 1))
            || ($head !== null && (! is_array($head) || ! is_string($head['name'] ?? null) || ! is_int($head['batch'] ?? null)))
            || ! self::isStringMap($state['capell_packages'] ?? null)
            || ! self::isStringMap($state['extensions'] ?? null), UnexpectedValueException::class, 'Backup manifest application state is invalid.');

        return new self(
            composerLockSha256: $lock,
            capellPackages: $state['capell_packages'],
            extensions: $state['extensions'],
            migrationHead: $head === null ? null : ['name' => $head['name'], 'batch' => $head['batch']],
            appKeyFingerprint: $key,
        );
    }

    /**
     * @return array{composer_lock_sha256: string|null, capell_packages: array<string, string>, extensions: array<string, string>, migration_head: array{name: string, batch: int}|null, app_key_fingerprint: string|null}
     */
    #[Override]
    public function toArray(): array
    {
        return [
            'composer_lock_sha256' => $this->composerLockSha256,
            'capell_packages' => $this->capellPackages,
            'extensions' => $this->extensions,
            'migration_head' => $this->migrationHead,
            'app_key_fingerprint' => $this->appKeyFingerprint,
        ];
    }

    /** @phpstan-assert-if-true array<string, string> $value */
    private static function isStringMap(mixed $value): bool
    {
        return is_array($value) && array_all($value, static fn (mixed $item, mixed $name): bool => is_string($name) && is_string($item));
    }
}
