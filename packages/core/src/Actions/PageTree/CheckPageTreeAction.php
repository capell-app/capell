<?php

declare(strict_types=1);

namespace Capell\Core\Actions\PageTree;

use Capell\Core\Data\PageTree\PageTreeHealthData;
use Capell\Core\Models\Page;
use Capell\Core\Support\PageTree\PageTreePlaces;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Finds pages the tree puts somewhere other than under their own parent. Reads only.
 *
 * @method static PageTreeHealthData run()
 */
final class CheckPageTreeAction
{
    use AsFake;
    use AsObject;

    public function handle(): PageTreeHealthData
    {
        return PageTreePlaces::read((new Page)->getConnection())->health();
    }
}
