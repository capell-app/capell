<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Capell\Admin\Support\Bin\Bin;
use Capell\Admin\Support\Bin\BinClock;
use Capell\Admin\Support\Media\MediaUseFinder;
use Capell\Core\Actions\HasRetainedDeletionDependenciesAction;
use Capell\Core\Actions\PageDeletedAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Support\Media\MediaUse;
use Capell\Core\Support\PageTree\PageTreeLock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * Deletes for good what has been in the bin longer than the site keeps it, a small portion at a time.
 *
 * What is in any doubt stays: something still used, something with records beneath it, and everything that was in the
 * bin before this site began to clear it, until the full time has passed since then.
 */
final class ClearBinAction
{
    use AsFake;
    use AsObject;

    public const int PORTION = 200;

    private const int MINUTES = 5;

    private const int CHUNK = 50;

    /** @return array{cleared: int, kept: int, failed: int} */
    public function handle(): array
    {
        $outcome = ['cleared' => 0, 'kept' => 0, 'failed' => 0];
        $days = Bin::days();

        if ($days === 0) {
            BinClock::stop();

            return $outcome;
        }

        BinClock::follow(Bin::models());

        $before = CarbonImmutable::instance(Date::now())->subDays($days);
        $end = Date::now()->addMinutes(self::MINUTES);

        foreach (Bin::models() as $class) {
            $since = BinClock::since($class);
            // Each kind has its own time: a package can arrive long after the site began to clear its pages.
            if (! $since instanceof CarbonImmutable) {
                continue;
            }

            if ($since->greaterThan($before)) {
                continue;
            }

            $model = new $class;

            // The newest first: what stands beneath a record was mostly made after it, and has to go before it.
            $keys = $this->expired($model, $before)->select($model->getQualifiedKeyName())->toBase()->lazyByIdDesc(self::CHUNK, $model->getQualifiedKeyName(), $model->getKeyName());

            foreach ($keys as $row) {
                if ($outcome['cleared'] >= self::PORTION || Date::now()->greaterThan($end)) {
                    return $outcome;
                }

                try {
                    $outcome[$this->clear($model, $row->{$model->getKeyName()}, $before, $days) ? 'cleared' : 'kept']++;
                } catch (Throwable $throwable) {
                    report($throwable);
                    $outcome['failed']++;
                }
            }
        }

        return $outcome;
    }

    /** @return Builder<Model> */
    private function expired(Model $model, CarbonImmutable $before): Builder
    {
        return $model->newQueryWithoutScopes()->whereNotNull($model->qualifyColumn('deleted_at'))->where($model->qualifyColumn('deleted_at'), '<=', $before);
    }

    private function clear(Model $model, mixed $key, CarbonImmutable $before, int $days): bool
    {
        $connection = $model->getConnection();

        return $connection->transaction(function () use ($connection, $model, $key, $before, $days): bool {
            $clear = function () use ($model, $key, $before, $days): bool {
                // Read again and locked: somebody may be bringing it back at this moment.
                $record = $this->expired($model, $before)->whereKey($key)->lockForUpdate()->first();

                if (! $record instanceof Model || $this->isNeeded($record)) {
                    return false;
                }

                $name = $record->getAttribute('name');

                // One line of our own instead of the one the record writes about itself.
                $isGone = activity()->withoutLogs(static function () use ($record): bool {
                    if ($record->forceDelete() !== true) {
                        return false;
                    }

                    // A page tells this by itself. Menus take an article out once they hear it is gone.
                    if ($record instanceof Pageable && ! $record instanceof Page) {
                        PageDeletedAction::run($record);
                    }

                    return true;
                });

                // Something refused it, so it is still in the bin.
                if ($isGone !== true) {
                    return false;
                }

                activity()
                    ->tap(static function (Activity $activity) use ($record): void {
                        $activity->subject_type = $record->getMorphClass();
                        $activity->subject_id = $record->getKey();
                    })
                    ->event('deleted')
                    ->withProperties(['name' => $name, 'deleted_at' => (string) $record->getAttribute('deleted_at')])
                    ->log(trans_choice('capell-admin::bin.cleared', $days, ['count' => $days, 'name' => is_string($name) ? $name : (string) $record->getKey()]));

                return true;
            };

            return $model instanceof Page ? PageTreeLock::run($connection, $clear) : $clear();
        });
    }

    private function isNeeded(Model $record): bool
    {
        if ($this->hasOtherCopies($record)) {
            return true;
        }

        if (HasRetainedDeletionDependenciesAction::run($record)) {
            return true;
        }

        if (Bin::isStillNeeded($record)) {
            return true;
        }

        return $this->hasPictureUsedElsewhere($record);
    }

    /** A draft copy of it in a workspace, or the record such a copy was made from, belongs to somebody's open work. */
    private function hasOtherCopies(Model $record): bool
    {
        $attributes = $record->getAttributes();

        if (! array_key_exists('workspace_id', $attributes)) {
            return false;
        }

        return (int) $attributes['workspace_id'] !== 0
            || (filled($attributes['uuid'] ?? null) && $record->newQueryWithoutScopes()->where('uuid', $attributes['uuid'])->whereKeyNot($record->getKey())->exists());
    }

    /** Its own pictures go with it, so it stays while one of them is shown anywhere else. */
    private function hasPictureUsedElsewhere(Model $record): bool
    {
        $pictures = Media::query()->whereIn('model_type', MediaUse::morphTypes($record))->where('model_id', $record->getKey())->get();

        return $pictures->contains(static fn (Media $picture): bool => resolve(MediaUseFinder::class)->isUsedBeside($picture, $record));
    }
}
