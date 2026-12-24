<?php

declare(strict_types=1);

namespace Capell\Core\Actions\PageTree;

use Capell\Core\Data\Database\SqlFragment;
use Capell\Core\Data\PageTree\PageTreeRepairData;
use Capell\Core\Models\Page;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\Core\Support\PageTree\PageTreePlaces;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Expression;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Rebuilds the page tree from each page's parent, keeping pages with the same parent in the order they are in.
 *
 * Only the tree numbers are written, straight to the table: no page's parent, address, status or dates
 * change, and no page event runs. All of it happens in one transaction, and is undone if the result is
 * not right.
 *
 * @method static PageTreeRepairData run(?Connection $connection = null)
 */
final class RepairPageTreeAction
{
    use AsFake;
    use AsObject;

    public function handle(?Connection $connection = null): PageTreeRepairData
    {
        $connection ??= (new Page)->getConnection();

        return PageTreeLock::run($connection, function () use ($connection): PageTreeRepairData {
            $places = PageTreePlaces::read($connection, lock: true);
            $health = $places->health();

            if ($health->isSound()) {
                return new PageTreeRepairData(0, $health->brokenParentIds);
            }

            $corrections = $places->corrections();

            foreach (array_chunk($corrections, 500, preserve_keys: true) as $chunk) {
                $connection->table((new Page)->getTable())->whereIntegerInRaw('id', array_keys($chunk))->update([
                    '_lft' => $this->numbers($chunk, 0),
                    '_rgt' => $this->numbers($chunk, 1),
                    'depth' => $this->numbers($chunk, 2),
                ]);
            }

            throw_unless(
                PageTreePlaces::read($connection, lock: true)->health()->isSound(),
                RuntimeException::class,
                'The page tree could not be put right, so nothing was changed.',
            );

            return new PageTreeRepairData(count($corrections), $health->brokenParentIds);
        });
    }

    /**
     * @param  array<int, array{int, int, int}>  $places
     * @param  0|1|2  $number
     * @return Expression<literal-string>
     */
    private function numbers(array $places, int $number): Expression
    {
        $cases = '';

        foreach ($places as $id => $place) {
            $cases .= sprintf(' when %d then %d', $id, $place[$number]);
        }

        return SqlFragment::raw('case id' . $cases . ' end')->expression();
    }
}
