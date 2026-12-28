<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Core\Support\Content\PageHeading;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;

/**
 * Lets a heading that is typed as plain words carry a little formatting too. The field with the words stays as it is.
 * Beside its label stands "Edit as HTML" or, once there is a formatted heading, "Formatted" with Edit and Remove.
 *
 * Give the field `afterLabel($heading->afterLabel())` and `belowContent($heading->belowContent())`, and put
 * `$heading->field()` in the same form. What is stored is cleaned here and again by the record ({@see PageHeading}).
 */
final readonly class FormattedHeading
{
    /**
     * @param  string  $wordsPath  where the form keeps the plain words, seen from the field
     * @param  string  $htmlPath  where the form keeps the formatted heading, seen from the field
     * @param  Closure|null  $offered  whether this person may format the heading here
     */
    public function __construct(
        private string $wordsPath,
        private string $htmlPath,
        private ?Closure $offered = null,
    ) {}

    public function field(): Hidden
    {
        return Hidden::make($this->htmlPath)
            ->rules(['nullable', 'string', 'max:' . PageHeading::MAX_LENGTH])
            // An empty value is sent too: it is how Remove reaches the record.
            ->dehydrateStateUsing(static fn (mixed $state): ?string => PageHeading::clean($state));
    }

    /** @return list<Text|Action> */
    public function afterLabel(): array
    {
        return [
            Text::make(__('capell-admin::form.heading_formatted'))
                ->badge()
                ->color('gray')
                ->visible(fn (Get $get): bool => $this->html($get) !== null),
            $this->editAction(),
            Action::make('removeFormattedHeading')
                ->label(__('capell-admin::button.remove'))
                ->link()
                ->extraAttributes(['class' => 'ms-3'])
                ->color('danger')
                ->size('sm')
                ->visible(fn (Get $schemaGet): bool => $this->isOffered() && $this->html($schemaGet) !== null)
                ->action(fn (Set $schemaSet): mixed => $schemaSet($this->htmlPath, null)),
        ];
    }

    /** @return list<Text|Action> */
    public function belowContent(): array
    {
        return [
            Text::make(__('capell-admin::form.heading_words_differ'))
                ->color('warning')
                ->visible(fn (Get $get): bool => $this->wordsDiffer($get)),
            Action::make('useNewTitle')
                ->label(__('capell-admin::button.use_new_title'))
                ->link()
                ->extraAttributes(['class' => 'ms-3'])
                ->size('sm')
                ->visible(fn (Get $schemaGet): bool => $this->isOffered() && $this->wordsDiffer($schemaGet))
                ->action(fn (Set $schemaSet): mixed => $schemaSet($this->htmlPath, null)),
        ];
    }

    /** Whether a formatted heading is there, so that the field with the words reports a change at once. */
    public function isFormatted(Get $get): bool
    {
        return $this->html($get) !== null;
    }

    private function editAction(): Action
    {
        return Action::make('editHeadingAsHtml')
            ->label(fn (Get $schemaGet): string => (string) ($this->html($schemaGet) === null ? __('capell-admin::button.edit_as_html') : __('capell-admin::button.edit')))
            ->link()
            ->size('sm')
            ->visible(fn (): bool => $this->isOffered())
            ->modalHeading(__('capell-admin::heading.edit_heading_as_html'))
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel(__('capell-admin::button.use_heading'))
            ->fillForm(fn (Get $schemaGet): array => [
                'html' => $this->html($schemaGet) ?? e($this->words($schemaGet)),
            ])
            ->schema([
                Textarea::make('html')
                    ->label(__('capell-admin::form.heading_html'))
                    ->helperText(__('capell-admin::form.heading_html_help', ['tags' => implode(', ', PageHeading::TAGS)]))
                    ->rows(3)
                    ->maxLength(PageHeading::MAX_LENGTH)
                    ->extraInputAttributes(['spellcheck' => 'false', 'class' => 'font-mono'])
                    ->live(debounce: 300)
                    ->required()
                    // Tags alone say nothing, and an empty heading would leave the page without one.
                    ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                        if (filled($value) && PageHeading::clean($value) === null) {
                            $fail(__('capell-admin::form.heading_html_empty'));
                        }
                    }),
                View::make('capell-admin::components.forms.formatted-heading-preview')
                    ->viewData(static fn (Get $get): array => ['heading' => PageHeading::preview($get('html'))]),
            ])
            ->action(function (array $data, Get $schemaGet, Set $schemaSet): void {
                $html = PageHeading::clean($data['html'] ?? null);

                // Without a tag and with the words of the title it is the title: there is nothing to keep beside it.
                $schemaSet($this->htmlPath, PageHeading::isPlain($html, $this->words($schemaGet)) ? null : $html);
            });
    }

    private function wordsDiffer(Get $get): bool
    {
        return PageHeading::differs($get($this->htmlPath), $this->words($get));
    }

    private function html(Get $get): ?string
    {
        return PageHeading::clean($get($this->htmlPath));
    }

    private function words(Get $get): string
    {
        $words = $get($this->wordsPath);

        return is_string($words) ? trim($words) : '';
    }

    private function isOffered(): bool
    {
        return ! $this->offered instanceof Closure || (bool) ($this->offered)();
    }
}
