<?php

declare(strict_types=1);

use Capell\Admin\Contracts\Media\AdminMediaFieldFactory;
use Capell\Admin\Filament\Components\Forms\CapellSelect;
use Capell\Admin\Filament\Components\Forms\SiteSelect;
use Capell\Admin\Tests\Fixtures\ImageSourceUploadForm;
use Capell\Admin\Tests\Fixtures\Livewire as LivewireFixture;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Livewire\Livewire;
use Override;

uses(CreatesAdminUser::class)
    ->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

it('drops the screen-reader "Select an option." line from any required Select that already has a value', function (): void {
    $requiredDescription = function (?int $value): ?string {
        $select = Select::make('choice')->options([1 => 'One'])->native(false)->required();
        Schema::make(LivewireFixture::make())
            ->statePath('data')
            ->components([$select])
            ->fill(['choice' => $value]);

        return $select->getRequiredDescription();
    };

    expect(Select::make('plain'))->toBeInstanceOf(CapellSelect::class)
        ->and(SiteSelect::make('site_id'))->toBeInstanceOf(CapellSelect::class)
        ->and($requiredDescription(1))->toBeNull()
        ->and($requiredDescription(null))->toBe(__('filament-forms::components.select.required_description'));
});

it('labels an ID-based image field Image, not the raw field name', function (): void {
    // Media adapters such as Curator name their field "image_id"; Filament builds the label from that name.
    app()->bind(AdminMediaFieldFactory::class, static fn (): AdminMediaFieldFactory => new class implements AdminMediaFieldFactory
    {
        #[Override]
        public function make(string $name): TextInput
        {
            return TextInput::make($name . '_id');
        }
    });

    $text = strip_tags(Livewire::test(ImageSourceUploadForm::class)->html());

    expect($text)->not->toContain('Image id')
        ->and($text)->toContain('Image');
});
