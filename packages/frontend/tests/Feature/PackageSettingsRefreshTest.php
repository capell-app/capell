<?php

declare(strict_types=1);
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\PackageTypeEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Site;
use Capell\Core\Settings\CoreSettings;
use Capell\Core\Support\Manifest\CapellManifestData;
use Capell\Frontend\Contracts\FrontendOutputCacheInvalidator;
use Capell\Frontend\Settings\FrontendSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Spatie\LaravelSettings\Events\SettingsSaved;

beforeEach(function (): void {
    $manifest = CapellManifestData::fromArray(capellManifestV3Array(
        name: 'vendor/refresh-banner',
        surfaces: ['frontend'],
        overrides: ['performance' => ['cacheSafety' => ['cacheable' => true, 'variesBy' => [], 'sensitiveOutput' => false, 'queueInvalidation' => true, 'invalidationSources' => [
            ['model' => Site::class, 'events' => ['updated']],
            ['settings' => FrontendSettings::class],
        ]]]],
    ));
    CapellCore::partialMock()->shouldReceive('getInstalledPackages')->andReturn(collect([
        $manifest->name => new PackageData(name: $manifest->name, type: PackageTypeEnum::Package, performanceBudget: $manifest->performance),
    ]));
    $this->invalidator = new class implements FrontendOutputCacheInvalidator
    {
        public int $calls = 0;

        public ?Throwable $failure = null;

        #[Override]
        public function invalidateAll(): void
        {
            $this->calls++;
            throw_if($this->failure instanceof Throwable, $this->failure);
        }
    };
    app()->instance(FrontendOutputCacheInvalidator::class, $this->invalidator);
});

it('refreshes stored pages once a setting the package declares is committed', function (): void {
    DB::transaction(function (): void {
        event(new SettingsSaved(new FrontendSettings));
        expect($this->invalidator->calls)->toBe(0);
    });

    expect($this->invalidator->calls)->toBe(1);
});

it('leaves stored pages alone when another setting is saved', function (): void {
    event(new SettingsSaved(new CoreSettings));

    expect($this->invalidator->calls)->toBe(0);
});

it('does not fail the save when the pages cannot be refreshed', function (): void {
    Exceptions::fake();
    $this->invalidator->failure = new RuntimeException('storage is full');

    event(new SettingsSaved(new FrontendSettings));

    Exceptions::assertReported(RuntimeException::class);
});
