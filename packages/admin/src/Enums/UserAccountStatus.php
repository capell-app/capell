<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

/**
 * Where an account stands on the Users list: still to accept an invitation,
 * able to sign in to the admin, or holding no role that opens the admin.
 */
enum UserAccountStatus: string
{
    case Invited = 'invited';
    case Active = 'active';
    case NoAdminAccess = 'no_admin_access';

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    public function label(): string
    {
        return (string) __('capell-admin::users_list.status.' . $this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Invited => 'warning',
            self::Active => 'success',
            self::NoAdminAccess => 'gray',
        };
    }
}
