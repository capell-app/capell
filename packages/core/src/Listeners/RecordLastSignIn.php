<?php

declare(strict_types=1);

namespace Capell\Core\Listeners;

use Capell\Core\Support\Database\RuntimeSchemaState;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Model;

/** Records when a person last signed in, for the Users list. */
final readonly class RecordLastSignIn
{
    public const string COLUMN = 'last_signed_in_at';

    public function __construct(private RuntimeSchemaState $schema) {}

    public function handle(Login $event): void
    {
        $user = $event->user;

        if (! $user instanceof Model || ! $this->schema->hasColumn($user->getTable(), self::COLUMN)) {
            return;
        }

        $now = now();

        // Through the base query, so signing in neither fires model events nor touches updated_at.
        $user->newQuery()->toBase()
            ->where($user->getKeyName(), $user->getKey())
            ->update([self::COLUMN => $now]);

        $user->setAttribute(self::COLUMN, $now);
        $user->syncOriginalAttribute(self::COLUMN);
    }
}
