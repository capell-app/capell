<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Support;

use Capell\Core\Actions\PageTree\CheckPageTreeAction;
use Capell\Core\Data\PageTree\PageTreeHealthData;
use Capell\Core\Models\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Several processes create, move and delete pages at the same moment, each on its own connection and each
 * committing as it goes. That is the only way to see whether two of them are given the same place.
 */
final class PageTreeRace
{
    public const int PAGES_LEFT = 52;

    private const int PEOPLE = 5;

    /**
     * @param  array<string, mixed>  $database  a migrated database that holds nothing uncommitted
     * @return array{failures: string, pages: int, health: PageTreeHealthData}
     */
    public static function run(array $database): array
    {
        throw_unless(function_exists('pcntl_fork'), RuntimeException::class, 'This proof needs the pcntl extension to start several processes.');

        config()->set('database.connections.page_tree_reader', $database);
        config()->set('database.connections.page_tree_writer', $database);

        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection('page_tree_reader');
        $barrier = sys_get_temp_dir() . '/page-tree-' . Str::uuid();
        $sites = [];

        try {
            $parents = [Page::factory()->createOne(), Page::factory()->createOne()];
            $sites = [$parents[0]->site_id, $parents[1]->site_id];
            $people = [];

            foreach (range(1, self::PEOPLE) as $number) {
                $person = pcntl_fork();

                if ($person === 0) {
                    self::changePages($number, $parents, $barrier);
                }

                $people[] = $person;
            }

            foreach ($people as $person) {
                pcntl_waitpid($person, $status);
            }

            return [
                'failures' => is_file($barrier . '.failed') ? (string) file_get_contents($barrier . '.failed') : '',
                'pages' => Page::query()->whereIn('site_id', $sites)->count(),
                'health' => CheckPageTreeAction::run(),
            ];
        } finally {
            Page::withTrashed()->whereIn('site_id', $sites)->toBase()->delete();
            DB::setDefaultConnection($previous);
            DB::purge('page_tree_reader');
            array_map(unlink(...), array_filter([$barrier, $barrier . '.failed'], is_file(...)));
        }
    }

    /** @param  array{Page, Page}  $parents */
    private static function changePages(int $number, array $parents, string $barrier): never
    {
        try {
            // The reader's connection belongs to the first process, so this one opens its own.
            DB::setDefaultConnection('page_tree_writer');
            DB::connection()->getPdo();
            file_put_contents($barrier, '.', FILE_APPEND);

            for ($waited = 0; (int) filesize($barrier) < self::PEOPLE && $waited < 10_000; $waited++) {
                Sleep::usleep(1000);
                clearstatcache();
            }

            foreach (range(1, 12) as $round) {
                $parent = $parents[$round % 2];
                $page = new Page(['name' => sprintf('%d-%d', $number, $round), 'site_id' => $parent->site_id, 'blueprint_id' => $parent->blueprint_id, 'layout_id' => $parent->layout_id]);
                $page->parent_id = $round % 3 === 0 ? null : $parent->id;
                $page->save();

                if ($round % 4 === 0) {
                    $page->parent_id = $page->parent_id === null ? $parent->id : null;
                    $page->save();
                }

                if ($round % 6 === 0) {
                    $page->forceDelete();
                }
            }
        } catch (Throwable $throwable) {
            file_put_contents($barrier . '.failed', $number . ': ' . $throwable->getMessage() . PHP_EOL, FILE_APPEND);
        }

        // Ending normally would close the first process's connection and run the test suite's shutdown again.
        posix_kill(posix_getpid(), SIGKILL);

        throw new RuntimeException('This process should have ended.');
    }
}
