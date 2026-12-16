<?php

declare(strict_types=1);

namespace Capell\Core\Support\Auth;

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Database\RuntimeSchemaState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

/**
 * The state behind a temporary admin password: whether the person has ever signed in, and whether
 * they must choose their own password before using the admin. Core owns the columns so this works on
 * every install; when the Password Policy package enforces forced changes, its own screen handles the
 * change and Core stands aside.
 */
final class TemporaryAdminPassword
{
    public const string FIRST_SIGNED_IN_COLUMN = 'first_signed_in_at';

    public const string MUST_CHANGE_COLUMN = 'must_change_password';

    private const string PASSWORD_POLICY_SETTINGS = 'Capell\\PasswordPolicy\\Settings\\PasswordPolicySettings';

    public function __construct(private readonly RuntimeSchemaState $schema) {}

    public function tracksSignIns(Model $user): bool
    {
        return $this->schema->hasColumn($user->getTable(), self::FIRST_SIGNED_IN_COLUMN);
    }

    /** A user whose sign-in history was not loaded counts as signed in, so their password is kept. */
    public function hasSignedIn(Model $user): bool
    {
        $attributes = $user->getAttributes();

        return ! array_key_exists(self::FIRST_SIGNED_IN_COLUMN, $attributes) || $attributes[self::FIRST_SIGNED_IN_COLUMN] !== null;
    }

    public function recordSignIn(Model $user): void
    {
        // The update below only fills an empty column, so a user loaded without it is still safe.
        if (! $this->tracksSignIns($user) || ($user->getAttributes()[self::FIRST_SIGNED_IN_COLUMN] ?? null) !== null) {
            return;
        }

        $now = now();

        // Through the base query, so signing in neither fires model events nor touches updated_at.
        $user->newQuery()->toBase()
            ->where($user->getKeyName(), $user->getKey())
            ->whereNull(self::FIRST_SIGNED_IN_COLUMN)
            ->update([self::FIRST_SIGNED_IN_COLUMN => $now]);

        $user->setAttribute(self::FIRST_SIGNED_IN_COLUMN, $now);
        $user->syncOriginalAttribute(self::FIRST_SIGNED_IN_COLUMN);
    }

    public function setPassword(Model $user, #[SensitiveParameter] string $password, bool $temporary): void
    {
        $user->forceFill(['password' => Hash::make($password)]);

        if ($this->schema->hasColumn($user->getTable(), self::MUST_CHANGE_COLUMN)) {
            $user->forceFill([self::MUST_CHANGE_COLUMN => $temporary]);
        }

        $user->save();

        if ($temporary) {
            $this->enablePasswordPolicyForcedChange();
        }
    }

    /**
     * Set the password only if the person has still never signed in, in one conditional update, so a
     * sign-in that lands between reading the user and writing cannot lose its password. Returns false
     * when someone has signed in, and nothing is written. An embedded install never writes a password:
     * the accounts belong to the host application.
     */
    public function setPasswordIfNeverSignedIn(Model $user, #[SensitiveParameter] string $password, bool $temporary): bool
    {
        if (InstallMode::isEmbedded() || ! $this->tracksSignIns($user)) {
            return false;
        }

        $values = ['password' => Hash::make($password)];

        if ($this->schema->hasColumn($user->getTable(), self::MUST_CHANGE_COLUMN)) {
            $values[self::MUST_CHANGE_COLUMN] = $temporary;
        }

        if ($user->usesTimestamps() && $user->getUpdatedAtColumn() !== null) {
            $values[$user->getUpdatedAtColumn()] = $user->freshTimestampString();
        }

        $updated = $user->newQuery()->toBase()
            ->where($user->getKeyName(), $user->getKey())
            ->whereNull(self::FIRST_SIGNED_IN_COLUMN)
            ->update($values);

        if ($updated === 0) {
            return false;
        }

        if ($temporary) {
            $this->enablePasswordPolicyForcedChange();
        }

        return true;
    }

    public function mustChange(Model $user): bool
    {
        // Read from the loaded attributes: a partially selected user must not throw under strict mode.
        return $this->schema->hasColumn($user->getTable(), self::MUST_CHANGE_COLUMN)
            && (bool) ($user->getAttributes()[self::MUST_CHANGE_COLUMN] ?? false);
    }

    /** Whether Core's own change-password screen should be shown to this person now. */
    public function requiresCoreChange(Model $user): bool
    {
        return $this->mustChange($user) && ! $this->passwordPolicyEnforcesForcedChange();
    }

    public function changePassword(Model $user, #[SensitiveParameter] string $password): void
    {
        $this->setPassword($user, $password, temporary: false);
    }

    public function passwordPolicyEnforcesForcedChange(): bool
    {
        $settings = $this->passwordPolicySettings();

        if ($settings === null || ! property_exists($settings, 'force_change_enabled')) {
            return false;
        }

        return (bool) $settings->force_change_enabled;
    }

    private function enablePasswordPolicyForcedChange(): void
    {
        $settings = $this->passwordPolicySettings();

        if ($settings === null || ! property_exists($settings, 'force_change_enabled') || ! method_exists($settings, 'save')) {
            return;
        }

        try {
            $settings->force_change_enabled = true;
            $settings->save();
        } catch (Throwable $throwable) {
            Log::warning('Capell could not turn on the Password Policy forced password change.', [
                'exception' => $throwable::class,
                'message' => $throwable->getMessage(),
            ]);
        }
    }

    private function passwordPolicySettings(): ?object
    {
        if (! class_exists(self::PASSWORD_POLICY_SETTINGS)) {
            return null;
        }

        try {
            $settings = resolve(self::PASSWORD_POLICY_SETTINGS);
        } catch (Throwable) {
            // The package is present but its settings are not migrated yet.
            return null;
        }

        return is_object($settings) ? $settings : null;
    }
}
