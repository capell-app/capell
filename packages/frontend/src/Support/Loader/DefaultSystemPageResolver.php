<?php

declare(strict_types=1);

namespace Capell\Frontend\Support\Loader;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PageTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\Creator\PageCreator;
use Capell\Frontend\Contracts\SystemPageResolver;

final class DefaultSystemPageResolver implements SystemPageResolver
{
    public function resolve(string $type, Site $site, Language $language): ?Pageable
    {
        $page = PageLoader::getSystemPage($site, $language, $type);

        if ($page instanceof Pageable || ! $this->shouldAutoCreateMissingPage($type)) {
            return $page;
        }

        return match ($type) {
            PageTypeEnum::NotFound->value => resolve(PageCreator::class)->createErrorPage($site, $site->getAllLanguages()),
            PageTypeEnum::Maintenance->value => resolve(PageCreator::class)->createMaintenancePage($site, $site->getAllLanguages()),
            default => null,
        };
    }

    private function shouldAutoCreateMissingPage(string $type): bool
    {
        if (! in_array($type, [PageTypeEnum::NotFound->value, PageTypeEnum::Maintenance->value], true)) {
            return false;
        }

        return config('capell-frontend.system_pages.auto_create_missing', true) === true;
    }
}
