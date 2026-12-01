<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Enums\EditorEnum;
use Capell\Admin\Filament\Concerns\OmitsRequiredDescriptionWhenFilled;
use Filament\Forms\Components\Select;
use Override;

class HtmlEditorSelect extends Select
{
    use OmitsRequiredDescriptionWhenFilled;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::form.html_editor'))
            ->default(EditorEnum::RichEditor)
            ->options(EditorEnum::class);
    }
}
