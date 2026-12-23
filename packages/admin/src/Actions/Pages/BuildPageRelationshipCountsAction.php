<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Data\Pages\PageRelationshipCountsData;
use Capell\Core\Contracts\Pageable;
use Illuminate\Database\Eloquent\Model;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildPageRelationshipCountsAction
{
    use AsFake;
    use AsObject;

    /** @param  Model&Pageable<covariant Model>  $page */
    public function handle(Model&Pageable $page): PageRelationshipCountsData
    {
        return PageRelationshipCountsData::fromPage($page);
    }
}
