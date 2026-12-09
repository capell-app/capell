<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

/** Reasons a page shows under "Needs attention" on the Pages list. */
enum PageAttentionEnum: string
{
    case MissingMetaDescription = 'missing_meta_description';
    case MissingTemplate = 'missing_template';
    case Orphaned = 'orphaned';

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public function label(): string
    {
        return match ($this) {
            self::MissingMetaDescription => (string) __('capell-admin::table.page_attention_missing_meta_description'),
            self::MissingTemplate => (string) __('capell-admin::table.page_attention_missing_template'),
            self::Orphaned => (string) __('capell-admin::table.page_attention_orphaned'),
        };
    }
}
