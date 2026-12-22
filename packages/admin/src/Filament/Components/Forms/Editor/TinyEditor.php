<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Editor;

use Capell\Admin\Filament\Components\Forms\Editor\Concerns\PublishesDraftImages;
use Override;

class TinyEditor extends \AmidEsfahani\FilamentTinyEditor\TinyEditor
{
    use PublishesDraftImages;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->minHeight(300)
            ->refuseLostImages();
    }
}
