<?php

declare(strict_types=1);

namespace Capell\Marketplace\Enums;

enum ExtensionKind: string
{
    case Theme = 'theme';
    case Widget = 'widget';
    case Integration = 'integration';
    case Field = 'field';
    case Block = 'block';
    case Tool = 'tool';

    public function getLabel(): string
    {
        return match ($this) {
            self::Theme => __('capell-marketplace::marketplace.kinds.theme'),
            self::Widget => __('capell-marketplace::marketplace.kinds.widget'),
            self::Integration => __('capell-marketplace::marketplace.kinds.integration'),
            self::Field => __('capell-marketplace::marketplace.kinds.field'),
            self::Block => __('capell-marketplace::marketplace.kinds.block'),
            self::Tool => __('capell-marketplace::marketplace.kinds.tool'),
        };
    }
}
