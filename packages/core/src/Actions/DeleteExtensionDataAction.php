<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Contracts\Extensions\DeletesExtensionData;
use Capell\Core\Data\PackageData;
use Capell\Core\Enums\ExtensionDataDeletionEnum;
use Capell\Core\Support\Extensions\ExtensionLifecycleRepository;
use Closure;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Delete the data of an extension, and say what became of it.
 *
 * An extension promises that its step is safe to run once. So it does not run again for an extension whose data was
 * deleted, until that extension is installed again and can have new data.
 *
 * @method static ExtensionDataDeletionEnum run(PackageData $package, ?Closure $onProgress = null)
 */
final class DeleteExtensionDataAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly ExtensionLifecycleRepository $lifecycle) {}

    /**
     * @param  (Closure(ExtensionDataDeletionEnum): void)|null  $onProgress  Told before the first thing is deleted, and
     *                                                                       again with the answer. A caller that is
     *                                                                       stopped in between still knows it began.
     */
    public function handle(PackageData $package, ?Closure $onProgress = null): ExtensionDataDeletionEnum
    {
        $outcome = $this->delete($package, $onProgress);

        if ($onProgress instanceof Closure) {
            $onProgress($outcome);
        }

        return $outcome;
    }

    private function delete(PackageData $package, ?Closure $onProgress): ExtensionDataDeletionEnum
    {
        if ($this->lifecycle->isDataDeleted($package->name)) {
            return ExtensionDataDeletionEnum::DeletedEarlier;
        }

        $deleters = $this->dataDeleters($package);

        if ($deleters === []) {
            return ExtensionDataDeletionEnum::NoStep;
        }

        if ($onProgress instanceof Closure) {
            $onProgress(ExtensionDataDeletionEnum::Started);
        }

        foreach ($deleters as $deleter) {
            $deleter->deleteExtensionData($package);
        }

        $this->lifecycle->rememberDataDeleted($package->name);

        return ExtensionDataDeletionEnum::Deleted;
    }

    /**
     * @return list<DeletesExtensionData>
     */
    private function dataDeleters(PackageData $package): array
    {
        return array_values(collect([
            $package->serviceProviderClass,
            ...$package->getProviderClasses(),
        ])
            ->filter(fn (?string $class): bool => is_string($class) && is_a($class, DeletesExtensionData::class, true))
            ->unique()
            ->map(fn (string $class): DeletesExtensionData => resolve($class))
            ->values()
            ->all());
    }
}
