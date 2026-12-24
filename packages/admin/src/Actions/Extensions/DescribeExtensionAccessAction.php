<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Extensions;

use Capell\Admin\Enums\RolePreset;
use Capell\Core\Facades\CapellCore;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Says in the owner's words who can use the extensions just added: "Editors and Administrators can now use Comments."
 *
 * @method static ?string run(array<string, list<string>> $access)
 */
final class DescribeExtensionAccessAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<string, list<string>>  $access  package name => default roles that gained a permission of it
     * @return string|null null when nobody gained anything
     */
    public function handle(array $access): ?string
    {
        $sentences = [];

        foreach ($access as $package => $roles) {
            $people = array_values(array_filter(array_map(
                static fn (string $role): ?string => RolePreset::tryFrom($role)?->people(),
                $roles,
            )));

            if ($people !== []) {
                $sentences[] = __('capell-admin::message.extension_access_gained', [
                    'people' => Arr::join($people, ', ', ' ' . __('capell-admin::message.extension_access_and') . ' '),
                    'extension' => CapellCore::hasPackage($package)
                        ? CapellCore::getPackage($package)->getShortName()
                        : Str::headline(Str::afterLast($package, '/')),
                ]);
            }
        }

        return $sentences === [] ? null : implode(' ', $sentences);
    }
}
