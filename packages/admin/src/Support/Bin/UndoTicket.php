<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Bin;

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;

/** Remembers, for the person who deleted something and only in their session, what Undo brings back. */
final class UndoTicket
{
    private const string KEY = 'capell-admin.bin.undo';

    private const int KEPT = 10;

    /**
     * @param  non-empty-list<Model>  $records
     * @return string|null the address the Undo button posts to, or null where there is no session or no such route
     */
    public static function addressFor(array $records): ?string
    {
        $route = Filament::getCurrentOrDefaultPanel()?->generateRouteName('undo-delete');

        if ($route === null || ! resolve(Router::class)->has($route) || auth()->id() === null) {
            return null;
        }

        $ticket = Str::random(40);
        $tickets = self::all();
        $tickets[$ticket] = [
            'person' => (string) auth()->id(),
            'records' => array_map(static fn (Model $record): array => [$record::class, $record->getKey(), (string) $record->getAttribute('deleted_at')], $records),
        ];
        session()->put(self::KEY, array_slice($tickets, -self::KEPT, preserve_keys: true));

        return route($route, ['ticket' => $ticket]);
    }

    /**
     * What is still in the bin from that one deletion. Something deleted again since has its own Undo.
     *
     * @return list<Model>
     */
    public static function recordsOf(string $ticket): array
    {
        $kept = self::all()[$ticket] ?? null;

        if (! is_array($kept) || ($kept['person'] ?? null) !== (string) auth()->id()) {
            return [];
        }

        $records = [];

        foreach ($kept['records'] ?? [] as [$class, $key, $deletedAt]) {
            $record = is_a($class, Model::class, true) ? new $class()->newQueryWithoutScopes()->whereKey($key)->first() : null;

            if ($record instanceof Model && $deletedAt !== '' && (string) $record->getAttribute('deleted_at') === $deletedAt) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /** @return array<string, mixed> */
    private static function all(): array
    {
        $tickets = session()->get(self::KEY, []);

        return is_array($tickets) ? $tickets : [];
    }
}
