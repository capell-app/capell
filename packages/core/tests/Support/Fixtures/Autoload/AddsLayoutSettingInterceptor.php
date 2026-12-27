<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Support\Fixtures\Autoload;

use Capell\Core\Contracts\ModelInterceptors\LayoutInterceptorInterface;
use Capell\Core\Models\Layout;

final class AddsLayoutSettingInterceptor implements LayoutInterceptorInterface
{
    public function beforeCreate(array $data): array
    {
        return [...$data, 'meta' => ['columns' => 2], 'admin' => ['notes' => 'Theirs', 'icon' => 'star']];
    }

    public function afterCreated(Layout $layout, array $data): void {}
}
