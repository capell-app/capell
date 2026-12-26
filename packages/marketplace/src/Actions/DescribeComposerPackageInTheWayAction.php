<?php

declare(strict_types=1);

namespace Capell\Marketplace\Actions;

use Capell\Marketplace\Data\MarketplaceComposerResultData;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Composer refuses to move a package that was not asked for. Its answer names that package in the middle of a
 * paragraph about locked versions, so this picks out the one to update first.
 */
final class DescribeComposerPackageInTheWayAction
{
    use AsFake;
    use AsObject;

    private const string PACKAGE = '[a-z0-9_.-]+\/[a-z0-9_.-]+';

    public function handle(MarketplaceComposerResultData $result): ?string
    {
        $output = $result->errorOutput . "\n" . $result->output;

        preg_match_all('/(' . self::PACKAGE . ') is locked to version (\S+)/i', $output, $locked, PREG_SET_ORDER);

        foreach ($locked as [, $package, $version]) {
            if (preg_match('/(' . self::PACKAGE . ') \S+ conflicts with ' . preg_quote($package, '/') . '[ .]/i', $output, $conflict) === 1) {
                return (string) __('capell-marketplace::marketplace.operations.update_first', [
                    'blocking' => $package,
                    'version' => $version,
                    'package' => $conflict[1],
                ]);
            }
        }

        return null;
    }
}
