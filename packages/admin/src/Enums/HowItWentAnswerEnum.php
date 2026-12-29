<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

enum HowItWentAnswerEnum: string
{
    case WentWell = 'went-well';
    case GotInTheWay = 'got-in-the-way';

    public function label(): string
    {
        return (string) match ($this) {
            self::WentWell => __('capell-admin::how_it_went.went_well'),
            self::GotInTheWay => __('capell-admin::how_it_went.got_in_the_way'),
        };
    }
}
