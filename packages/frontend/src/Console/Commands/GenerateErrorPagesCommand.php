<?php

declare(strict_types=1);

namespace Capell\Frontend\Console\Commands;

use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Creator\PageCreator;
use Capell\Frontend\Actions\GenerateAllErrorPageCachesAction;
use Capell\Frontend\Actions\RegenerateSiteErrorPagesAction;
use Capell\Frontend\Support\Error\ErrorPageRegenerationScope;
use Illuminate\Console\Command;

final class GenerateErrorPagesCommand extends Command
{
    protected $hidden = true;

    protected $signature = 'capell:generate-error-pages
        {--records-only : Make the error page of each site without drawing it}
        {--after-build : Draw the pages made before with the finished styles, and log what fails instead of stopping}';

    protected $description = 'Generate static error page caches for all enabled Capell sites';

    public function handle(ErrorPageRegenerationScope $scope, PageCreator $pages): int
    {
        // The installer asks for these two one after the other: each loads a lot of code the other has no use for.
        if ($this->option('records-only')) {
            Site::query()->enabled()->ordered()->each(static function (Site $site) use ($scope, $pages): void {
                $scope->whileGenerating((int) $site->getKey(), static fn (): Page => $pages->createErrorPage($site, $site->getAllLanguages()));
            });

            return self::SUCCESS;
        }

        if ($this->option('after-build')) {
            Site::query()->enabled()->ordered()->each(static function (Site $site): void {
                RegenerateSiteErrorPagesAction::run((int) $site->getKey(), true, true);
            });

            return self::SUCCESS;
        }

        $total = GenerateAllErrorPageCachesAction::run();

        $this->info(sprintf('Generated static error page caches for %d site(s).', $total));

        return self::SUCCESS;
    }
}
