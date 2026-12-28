<?php

declare(strict_types=1);

use Capell\Core\Actions\Upgrade\RunPublishedDatabaseMigrationsAction;
use Capell\Core\Data\MigrationRunResult;
use Capell\Frontend\Tests\Support\FrontendLifecycleHost;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    $this->host = new FrontendLifecycleHost(app());
});

afterEach(function (): void {
    $this->host->restore();
});

it('fails frontend lifecycle commands when required asset publication fails', function (string $command, string $failedTag): void {
    RunPublishedDatabaseMigrationsAction::mock()
        ->shouldReceive('handle')
        ->andReturn(new MigrationRunResult(Command::SUCCESS, ''));
    $this->host->failPublishing($failedTag);
    $viteConfig = "export default { input: ['resources/js/app.js'] };\n";
    File::put(base_path('vite.config.js'), $viteConfig);
    $output = new BufferedOutput;

    expect(Artisan::call($command, ['--no-interaction' => true], $output))->toBe(Command::FAILURE)
        ->and($output->fetch())->toContain('vendor:publish --tag=' . $failedTag, '7')
        ->not->toContain('successfully')
        // Nothing that comes after the files that are missing has been done.
        ->and(config_path('paginateroute.php'))->not->toBeFile()
        ->and(resource_path('css/capell/frontend.css'))->not->toBeFile()
        ->and(File::get(base_path('vite.config.js')))->toBe($viteConfig);
})->with([
    'install assets' => ['capell:frontend-install', 'capell-frontend-assets'],
    'install publish' => ['capell:frontend-install', 'capell-frontend-publish'],
    'upgrade assets' => ['capell:frontend-upgrade', 'capell-frontend-assets'],
    'upgrade publish' => ['capell:frontend-upgrade', 'capell-frontend-publish'],
]);
