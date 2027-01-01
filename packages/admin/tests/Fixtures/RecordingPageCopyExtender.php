<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures;

use Capell\Admin\Contracts\Extenders\PageCopyFormExtender;
use Capell\Core\Models\Page;
use Filament\Forms\Components\Toggle;
use Override;
use RuntimeException;

final class RecordingPageCopyExtender implements PageCopyFormExtender
{
    /** @var list<array{int, int, mixed}> */
    public array $copies = [];

    public function __construct(private readonly bool $fails = false) {}

    #[Override]
    public function fields(Page $original): array
    {
        return [Toggle::make('acme_own_things')->default(true)];
    }

    #[Override]
    public function copied(Page $original, Page $copy, array $data): void
    {
        throw_if($this->fails, RuntimeException::class, 'The extender failed.');

        $this->copies[] = [$original->id, $copy->id, $data['acme_own_things'] ?? null];
    }
}
