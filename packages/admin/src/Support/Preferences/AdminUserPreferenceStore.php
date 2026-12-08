<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Preferences;

use Capell\Core\Support\Database\RuntimeSchemaState;
use Capell\Core\Support\TableName;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

/**
 * Per-person admin interface choices, such as whether a list shows rows or
 * cards. One row per person and key in its own table, so the host's users
 * table is never changed. Reads fall back to the given default while the
 * table is not migrated yet, and writes are then skipped.
 */
final class AdminUserPreferenceStore
{
    public const int MaxKeyLength = 120;

    public function __construct(private readonly RuntimeSchemaState $schema) {}

    public static function table(): string
    {
        return TableName::resolve('capell_admin_user_preferences');
    }

    public function get(?Authenticatable $user, string $key, mixed $default = null): mixed
    {
        if (! $this->usable($user, $key)) {
            return $default;
        }

        $raw = DB::table(TableName::resolve('capell_admin_user_preferences'))
            ->where('user_id', (string) $user->getAuthIdentifier())
            ->where('key', $key)
            ->value('value');

        if (! is_string($raw)) {
            return $default;
        }

        try {
            return json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $default;
        }
    }

    public function put(?Authenticatable $user, string $key, mixed $value): void
    {
        if (! $this->usable($user, $key)) {
            return;
        }

        $now = now();

        DB::table(TableName::resolve('capell_admin_user_preferences'))->upsert(
            [[
                'user_id' => (string) $user->getAuthIdentifier(),
                'key' => $key,
                'value' => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['user_id', 'key'],
            ['value', 'updated_at'],
        );
    }

    /** @phpstan-assert-if-true Authenticatable $user */
    private function usable(?Authenticatable $user, string $key): bool
    {
        if (! $user instanceof Authenticatable || $key === '' || strlen($key) > self::MaxKeyLength) {
            return false;
        }

        $identifier = $user->getAuthIdentifier();

        if (! is_int($identifier) && ! is_string($identifier)) {
            return false;
        }

        try {
            return $this->schema->hasTable(self::table());
        } catch (Throwable) {
            return false;
        }
    }
}
