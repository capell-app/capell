<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Users;

use Capell\Core\Enums\Install\InstallMode;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Answers a question about people's roles and permissions once per request, so a list that
 * asks it several times on every row reads the tables once.
 *
 * The answers live on the request itself, so the next request on the same worker starts
 * empty, and a queue job or console command keeps nothing. Every database write, commit or
 * rollback, on any table and any connection, and the start of every queued job, drops them
 * all: a permission taken away is seen by the very next question, even when it went through
 * a raw query that fires no model event.
 *
 * Its limit: a change made by another process is not seen until the next request. Code that
 * takes a lock and then checks again must read the tables itself, not ask through here.
 */
final class AccountQuestionMemo
{
    private const string ATTRIBUTE = 'capell.account_question_memo';

    /** Only ever goes up, and is shared by nested requests, so an answer from before a write never matches. */
    private static int $changes = 0;

    /** Anything that is not plainly a select counts as a write. */
    public static function forgetAfterWrite(QueryExecuted $event): void
    {
        if (preg_match('/^[\s(]*select\b/i', $event->sql) !== 1) {
            self::forget();
        }
    }

    public static function forget(): void
    {
        self::$changes++;
    }

    /**
     * @template TValue of bool|array<array-key, mixed>|null
     *
     * @param  list<Model>  $people
     * @param  list<int|string|null>  $about  whatever else the answer depends on
     * @param  Closure(): TValue  $resolve
     * @return TValue
     */
    public static function remember(string $question, array $people, array $about, Closure $resolve): mixed
    {
        $request = self::request();

        // Two people not saved yet would look like the same one.
        if (! $request instanceof Request || array_any($people, static fn (Model $person): bool => $person->getKey() === null)) {
            return $resolve();
        }

        $key = self::key($question, $people, $about);
        $kept = self::kept($request);

        if (array_key_exists($key, $kept)) {
            /** @var TValue $answer */
            $answer = $kept[$key];

            return $answer;
        }

        $changesBefore = self::$changes;
        $answer = $resolve();

        if ($changesBefore === self::$changes) {
            // Read again: this question may have asked, and kept, others on the way.
            $request->attributes->set(self::ATTRIBUTE, [
                'changes' => $changesBefore,
                'answers' => [...self::kept($request), $key => $answer],
            ]);
        }

        return $answer;
    }

    /** The request answers may be kept on: a page view or a Livewire update whose writes are all announced. */
    private static function request(): ?Request
    {
        $request = app()->bound('request') ? resolve('request') : null;

        if (! $request instanceof Request || $request->route() === null) {
            return null;
        }

        if (! in_array($request->getRealMethod(), ['GET', 'HEAD'], true) && ! $request->hasHeader('X-Livewire')) {
            return null;
        }

        return array_any(DB::getConnections(), static fn (Connection $connection): bool => $connection->getEventDispatcher() === null)
            ? null
            : $request;
    }

    /** @return array<string, bool|array<array-key, mixed>|null> */
    private static function kept(Request $request): array
    {
        /** @var array{changes: int, answers: array<string, bool|array<array-key, mixed>|null>}|null $memo */
        $memo = $request->attributes->get(self::ATTRIBUTE);

        return $memo !== null && $memo['changes'] === self::$changes ? $memo['answers'] : [];
    }

    /**
     * @param  list<Model>  $people
     * @param  list<int|string|null>  $about
     */
    private static function key(string $question, array $people, array $about): string
    {
        $connection = DB::connection();

        return serialize([
            $question,
            array_map(static fn (Model $person): array => [$person::class, $person->getMorphClass(), (string) $person->getKey()], $people),
            $about,
            $connection->getName(),
            $connection->getDatabaseName(),
            resolve(PermissionRegistrar::class)->teams,
            InstallMode::isEmbedded(),
            config('capell.roles.super_admin'),
            config('filament-shield.super_admin.name'),
        ]);
    }
}
