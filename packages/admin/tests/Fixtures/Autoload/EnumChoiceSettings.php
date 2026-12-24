<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Autoload;

use Capell\Admin\Enums\SidebarCollapseEnum;
use Capell\Core\Contracts\SettingsContract;
use Spatie\LaravelSettings\Settings;

final class EnumChoiceSettings extends Settings implements SettingsContract
{
    public string $text_choice = 'none';

    public int $number_choice = 301;

    /** @var list<string> */
    public array $list_choice = [];

    public SidebarCollapseEnum $enum_choice = SidebarCollapseEnum::None;

    public static function group(): string
    {
        return 'abstract-page-test';
    }
}
