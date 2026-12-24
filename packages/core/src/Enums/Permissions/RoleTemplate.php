<?php

declare(strict_types=1);

namespace Capell\Core\Enums\Permissions;

/**
 * The three default roles a person is given on one site: Author writes and previews,
 * Editor also publishes and restores, and Administrator also runs the site, its
 * settings and its people. The permissions each one holds are answered by
 * RoleTemplatePermissions. Anything else is a custom role.
 */
enum RoleTemplate: string
{
    case Author = 'author';
    case Editor = 'editor';
    case Administrator = 'administrator';

    /**
     * The roles that hold a standalone role, named by its `capell.roles` key. Each role adds to the
     * one before it, so a role is held by itself and by every one after it. There is no super admin
     * role in an embedded install, so `super_admin` is answered as `administrator`.
     *
     * @return list<self>
     */
    public static function holdingStandaloneRole(string $roleKey): array
    {
        return match ($roleKey) {
            'author' => [self::Author, self::Editor, self::Administrator],
            'editor' => [self::Editor, self::Administrator],
            'administrator', 'super_admin' => [self::Administrator],
            default => [],
        };
    }

    /** The default role a standalone role name stands for, or null for a custom role. */
    public static function forRoleName(string $roleName): ?self
    {
        foreach (self::cases() as $template) {
            if ($template->roleName() === $roleName) {
                return $template;
            }
        }

        return null;
    }

    /** The name of the role that carries this default in a standalone install. */
    public function roleName(): string
    {
        $configured = config('capell.roles.' . $this->value);

        return is_string($configured) && $configured !== '' ? $configured : $this->value;
    }
}
