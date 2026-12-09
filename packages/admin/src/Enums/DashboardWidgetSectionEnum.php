<?php

declare(strict_types=1);

namespace Capell\Admin\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The three groups dashboard settings sorts widgets into. The dashboard shows
 * them in case order: Content first, then Health, then Marketing.
 */
enum DashboardWidgetSectionEnum: string implements HasLabel
{
    case Content = 'content';
    case Health = 'health';
    case Marketing = 'marketing';

    /**
     * A contributor's declared section, else the widget class's static dashboardSection(),
     * else the section of a Core widget, else Content.
     */
    public static function resolve(mixed $declared, ?string $widgetClass = null): self
    {
        if ($declared instanceof self) {
            return $declared;
        }

        if (is_string($declared) && ($section = self::tryFrom($declared)) instanceof self) {
            return $section;
        }

        if (is_string($widgetClass) && method_exists($widgetClass, 'dashboardSection')) {
            $section = $widgetClass::dashboardSection();

            if ($section instanceof self) {
                return $section;
            }
        }

        if (is_string($widgetClass) && ($widget = FilamentWidgetEnum::tryFrom($widgetClass)) instanceof FilamentWidgetEnum) {
            return $widget->section();
        }

        return self::Content;
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Content => __('capell-admin::dashboard.section_content'),
            self::Health => __('capell-admin::dashboard.section_health'),
            self::Marketing => __('capell-admin::dashboard.section_marketing'),
        };
    }
}
