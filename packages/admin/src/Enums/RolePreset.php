<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

use Capell\Core\Enums\Permissions\RoleTemplate;

/**
 * The three default roles every site has, in plain words: Author, Editor and Administrator.
 *
 * Each is seeded as an ordinary role holding exactly its RoleTemplatePermissions list, which
 * also powers "Reset to default". Anything else is a custom role, edited on the permission grid.
 */
enum RolePreset: string
{
    case Author = 'author';
    case Editor = 'editor';
    case Administrator = 'administrator';

    public static function forRoleName(string $roleName): ?self
    {
        $template = RoleTemplate::forRoleName($roleName);

        return $template instanceof RoleTemplate ? self::from($template->value) : null;
    }

    /** The default role an extension means: it declares `editor`, whatever this site calls its Editor role. */
    public static function forDeclaredName(string $roleName): ?self
    {
        return self::tryFrom($roleName) ?? self::forRoleName($roleName);
    }

    public function template(): RoleTemplate
    {
        return RoleTemplate::from($this->value);
    }

    public function roleName(): string
    {
        return $this->template()->roleName();
    }

    public function label(): string
    {
        return match ($this) {
            self::Author => (string) __('capell-admin::role_presets.author.label'),
            self::Editor => (string) __('capell-admin::role_presets.editor.label'),
            self::Administrator => (string) __('capell-admin::role_presets.administrator.label'),
        };
    }

    /** The people who hold the role, as in "Editors". */
    public function people(): string
    {
        return match ($this) {
            self::Author => (string) __('capell-admin::role_presets.author.people'),
            self::Editor => (string) __('capell-admin::role_presets.editor.people'),
            self::Administrator => (string) __('capell-admin::role_presets.administrator.people'),
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Author => (string) __('capell-admin::role_presets.author.description'),
            self::Editor => (string) __('capell-admin::role_presets.editor.description'),
            self::Administrator => (string) __('capell-admin::role_presets.administrator.description'),
        };
    }

    /**
     * @return list<string>
     */
    public function canDo(): array
    {
        return match ($this) {
            self::Author => [
                (string) __('capell-admin::role_presets.author.can.write'),
                (string) __('capell-admin::role_presets.author.can.addresses'),
                (string) __('capell-admin::role_presets.author.can.media'),
            ],
            self::Editor => [
                (string) __('capell-admin::role_presets.editor.can.author'),
                (string) __('capell-admin::role_presets.editor.can.publish'),
                (string) __('capell-admin::role_presets.editor.can.restore'),
            ],
            self::Administrator => [
                (string) __('capell-admin::role_presets.administrator.can.editor'),
                (string) __('capell-admin::role_presets.administrator.can.delete'),
                (string) __('capell-admin::role_presets.administrator.can.site'),
                (string) __('capell-admin::role_presets.administrator.can.people'),
                (string) __('capell-admin::role_presets.administrator.can.restrictions'),
                (string) __('capell-admin::role_presets.administrator.can.figures'),
            ],
        };
    }

    /**
     * @return list<string>
     */
    public function cannotDo(): array
    {
        return match ($this) {
            self::Author => [
                (string) __('capell-admin::role_presets.author.cannot.publish'),
                (string) __('capell-admin::role_presets.author.cannot.site'),
            ],
            self::Editor => [
                (string) __('capell-admin::role_presets.editor.cannot.delete'),
                (string) __('capell-admin::role_presets.editor.cannot.site'),
            ],
            self::Administrator => [
                (string) __('capell-admin::role_presets.administrator.cannot.other_sites'),
                (string) __('capell-admin::role_presets.administrator.cannot.shared'),
            ],
        };
    }
}
