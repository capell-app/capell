<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

/** Whether a table shows its records as rows or as cards. */
enum TableLayoutEnum: string
{
    case Grid = 'grid';

    case List = 'list';

    public function other(): self
    {
        return $this === self::Grid ? self::List : self::Grid;
    }

    public function switchLabel(): string
    {
        return (string) __('capell-admin::table.layout_switch_to_' . $this->other()->value);
    }

    public function switchIcon(): string
    {
        return $this->other() === self::Grid ? 'heroicon-o-squares-2x2' : 'heroicon-o-list-bullet';
    }
}
