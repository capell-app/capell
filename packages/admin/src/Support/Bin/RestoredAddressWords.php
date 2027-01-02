<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Bin;

use Capell\Core\Support\Url\FreeAddressesForRestore;

/** Says which page comes back at another address, because its old one belongs to somebody else now. */
final class RestoredAddressWords
{
    public static function before(FreeAddressesForRestore $addresses): string
    {
        $lines = [];

        foreach ($addresses->moved as $old => $new) {
            $lines[] = (string) __('capell-admin::bin.address_offer', ['old' => $old, 'new' => $new]);
        }

        return implode(' ', [...$lines, ...self::lost($addresses)]);
    }

    public static function after(FreeAddressesForRestore $addresses): string
    {
        $lines = [];

        foreach ($addresses->moved as $old => $new) {
            $lines[] = (string) __('capell-admin::bin.address_changed', ['old' => $old, 'new' => $new]);
        }

        return implode(' ', [...$lines, ...self::lost($addresses)]);
    }

    /** @return list<string> */
    private static function lost(FreeAddressesForRestore $addresses): array
    {
        return array_map(static fn (string $address): string => (string) __('capell-admin::bin.old_address_lost', ['address' => $address]), $addresses->lost);
    }
}
