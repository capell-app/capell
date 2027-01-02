<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Actions\Media\UploadSiteMediaAction;
use Capell\Admin\Filament\Resources\Media\Tables\PicturePickerTable;
use Capell\Admin\Support\Media\LibraryUploadRule;
use Capell\Admin\Support\Media\MediaDisplay;
use Capell\Core\Enums\MediaCollectionEnum;
use Capell\Core\Enums\MediaConversionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\PictureInMedia;
use Capell\Core\Support\Media\VisitorMedia;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\ModalTableSelect;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Support\Livewire\Partials\PartialsComponentHook;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Override;
use Throwable;

/**
 * Chooses a picture that the record's site keeps in Media, or adds one there, in a window. The record names that one
 * picture, so there is no copy, and replacing it in Media changes it wherever it is used.
 */
final class PictureFromMediaSelect extends ModalTableSelect
{
    private MediaCollectionEnum $place = MediaCollectionEnum::Image;

    private string|Closure|null $pictureName = null;

    private bool|Closure $replacesAPicture = false;

    private ?Closure $takeOffUsing = null;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('capell-admin::media_usage.from_media'))
            ->live()
            ->tableConfiguration(PicturePickerTable::class)
            // A repeater copies its fields, so each of these asks the field it is called for.
            ->tableArguments(static fn (PictureFromMediaSelect $component): array => ['siteId' => $component->siteId()])
            ->getOptionLabelUsing(static fn (PictureFromMediaSelect $component, mixed $value): ?HtmlString => $component->nameOf($value))
            ->validationMessages(['in' => __('capell-admin::media_usage.from_media_refused')])
            ->selectAction(static fn (PictureFromMediaSelect $component, Action $action): Action => $component->window($action))
            ->registerActions([static fn (PictureFromMediaSelect $component): Action => $component->takeOffAction()]);
    }

    /** The site a form is about: the one chosen in it, which may stand one level above the picture, or its record's. */
    public static function siteIn(Get $get, ?Model $record): ?int
    {
        if ($record instanceof Site) {
            return PictureInMedia::siteOf($record);
        }

        $chosen = $get('site_id') ?? $get('../site_id');

        return match (true) {
            is_numeric($chosen) => (int) $chosen,
            // Emptied in the form, so the record is about to be for every site, whatever is stored still.
            self::asksForSite($get) => null,
            $record instanceof Model => PictureInMedia::siteOf($record),
            default => null,
        };
    }

    /** Whether this person can choose from Media here. Without that, a picture field only uploads. */
    public static function isOffered(Get $get, ?Model $record): bool
    {
        $siteId = self::siteIn($get, $record);

        return $siteId !== null && SiteAccess::current()->canSiteId($siteId) && Gate::allows('viewAny', Media::class);
    }

    /** The picture that the field holds, for a preview beside it. Nothing for one this person or a visitor may not see. */
    public static function previewUrl(mixed $state): string
    {
        $picture = self::find($state);

        return $picture instanceof Media && $picture->isImage() && VisitorMedia::mayBeShown($picture)
            ? $picture->getAvailableUrl([MediaConversionEnum::Small->value, MediaConversionEnum::Thumbnail->value])
            : '';
    }

    public function place(MediaCollectionEnum $place): static
    {
        $this->place = $place;

        return $this;
    }

    /** What the picture is, where a form has more than one: it is read out with each button. */
    public function pictureName(string|Closure|null $name): static
    {
        $this->pictureName = $name;

        return $this;
    }

    /** Whether the record shows another picture at the moment, such as an upload of its own. */
    public function replacesAPicture(bool|Closure $condition): static
    {
        $this->replacesAPicture = $condition;

        return $this;
    }

    /** Takes off the picture that the record shows while none of Media is chosen. */
    public function takeOffUsing(?Closure $callback): static
    {
        $this->takeOffUsing = $callback;

        return $this;
    }

    /**
     * A number that was sent and not offered cannot be saved.
     *
     * @return array<string>|null
     */
    #[Override]
    public function getInValidationRuleValues(): ?array
    {
        $state = $this->getState();

        return blank($state) || $this->nameOf($state) instanceof HtmlString ? null : [];
    }

    #[Override]
    public function toEmbeddedHtml(): string
    {
        $state = $this->getState();
        $shown = blank($state) ? '' : ($this->nameOf($state) ?? new HtmlString(e(__('capell-admin::event-sourcing.record_not_available'))))->toHtml();
        $buttons = '';

        foreach ($this->isDisabled() ? [] : ['select', 'takeOff'] as $name) {
            $action = $this->getAction($name);

            if ($action instanceof Action && $action->isVisible()) {
                $buttons .= ($name === 'select' ? $this->dressWindowButton($action) : $action)->toHtml();
            }
        }

        return $this->wrapEmbeddedHtml(
            '<div id="' . e($this->getId()) . '" role="group" aria-label="' . e($this->nameForReading((string) __('capell-admin::media_usage.from_media'))) . '" class="capell-picture-from-media">'
            . $shown
            . ($buttons === '' ? '' : '<div class="capell-picture-from-media-actions">' . $buttons . '</div>')
            . '</div>',
            labelTag: 'div',
        );
    }

    /** Whether the form holds a site at all, chosen or not. A short form may leave it out. */
    private static function asksForSite(Get $get): bool
    {
        return array_any(['', '../'], static function (string $level) use ($get): bool {
            $values = $get($level);

            return is_array($values) && array_key_exists('site_id', $values);
        });
    }

    private static function find(mixed $state): ?Media
    {
        return is_numeric($state) ? SiteAccess::current()->query(Media::class)->find((int) $state) : null;
    }

    /** What the window asked for is there now, so the red line goes, under whichever of the two it stood. */
    private function clearTheReason(Field $component, Component $livewire): void
    {
        $livewire->resetErrorBag([$component->resolveRelativeStatePath('file'), $component->resolveRelativeStatePath('selection')]);
    }

    /** Taking an upload away asks Filament to draw nothing, so the window asks for itself: the list is back then. */
    private function showWhatIsChosen(Field $component, Component $livewire): void
    {
        $this->clearTheReason($component, $livewire);

        resolve(PartialsComponentHook::class)->renderPartial($livewire, static function () use ($livewire): array {
            $window = method_exists($livewire, 'getMountedAction') ? $livewire->getMountedAction() : null;

            return $window instanceof Action ? ['action-modals.' . $window->getNestingIndex() => $window->renderModal()] : [];
        });
    }

    private function ownerOfPicture(): ?Model
    {
        $record = $this->getRecord();

        return $record instanceof Model ? $record : null;
    }

    private function siteId(): ?int
    {
        return self::siteIn($this->makeGetUtility(), $this->ownerOfPicture());
    }

    private function nameOf(mixed $value): ?HtmlString
    {
        $picture = self::find($value);

        if ($picture instanceof Media && PictureInMedia::mayBeShownOn($picture, $this->siteId())) {
            return $this->entry($picture);
        }

        $record = $this->getRecord();

        // What the record had already does not stop it from being saved, such as when it moves to another site.
        if (! $record instanceof Model || ! is_numeric($value) || PictureInMedia::namedBy($record, $this->place) !== (int) $value) {
            return null;
        }

        return new HtmlString(e($picture instanceof Media ? MediaDisplay::name($picture) : (string) __('capell-admin::event-sourcing.record_not_available')));
    }

    private function entry(Media $picture): HtmlString
    {
        $url = $picture->getAvailableUrl([MediaConversionEnum::Small->value, MediaConversionEnum::Thumbnail->value]);

        return new HtmlString('<figure class="capell-picture-from-media-shown">'
            . '<img src="' . e($url) . '" alt="" />'
            . '<figcaption>' . e(MediaDisplay::name($picture)) . '</figcaption></figure>');
    }

    private function nameForReading(string $button): string
    {
        $name = $this->evaluate($this->pictureName);

        return is_string($name) && $name !== '' ? $button . ': ' . $name : $button;
    }

    private function window(Action $action): Action
    {
        return $action
            ->iconPosition(IconPosition::Before)
            ->size('sm')
            ->visible(fn (): bool => self::isOffered($this->makeGetUtility(), $this->ownerOfPicture()))
            ->slideOver(false)
            ->modalHeading($this->nameForReading((string) __('capell-admin::media_usage.from_media_placeholder')))
            ->modalWidth(Width::FiveExtraLarge)
            // A page of pictures is longer than the screen, and the button to use one stays in sight.
            ->stickyModalFooter()
            ->modalSubmitActionLabel(__('capell-admin::media_usage.picker_use'))
            // The upload writes its file once the picture is stored for good, so nothing may hold that back.
            ->databaseTransaction(false)
            ->schema([
                FileUpload::make('file')
                    ->label(__('capell-admin::media_usage.picker_upload'))
                    ->helperText(__('capell-admin::media_usage.picker_upload_help', ['limit' => LibraryUploadRule::maximumSize()]))
                    ->acceptedFileTypes(LibraryUploadRule::PICTURE_TYPES)
                    ->validationMessages(['mimetypes' => __('capell-admin::media.upload_picture_types')])
                    ->rule(new LibraryUploadRule)
                    ->maxSize(LibraryUploadRule::maximumKilobytes())
                    ->storeFiles(false)
                    ->live()
                    ->afterStateUpdated($this->showWhatIsChosen(...))
                    ->visible(static fn (): bool => Gate::allows('create', Media::class)),
                // The new file is the one that is used, so no other stands beside it with a tick.
                Text::make(__('capell-admin::media_usage.picker_new_chosen'))
                    ->visible(static fn (Get $get): bool => filled($get('file'))),
                $this->getTableSelect()
                    ->live()
                    ->afterStateUpdated($this->clearTheReason(...))
                    ->visible(static fn (Get $get): bool => blank($get('file'))),
            ])
            ->action(static fn (PictureFromMediaSelect $component, array $data) => $component->use($data));
    }

    /** The button as the field stands now. It is made once in a request, and the window it opens changes the field. */
    private function dressWindowButton(Action $action): Action
    {
        $isChange = filled($this->getState()) || (bool) $this->evaluate($this->replacesAPicture);
        $label = (string) ($isChange ? __('capell-admin::button.change') : __('capell-admin::media_usage.from_media_placeholder'));

        $action
            ->label($label)
            ->icon($isChange ? null : Heroicon::OutlinedPhoto)
            ->color($isChange ? 'primary' : 'gray')
            ->extraAttributes(['aria-label' => $this->nameForReading($label)], merge: true);

        return $isChange ? $action->link() : $action->button();
    }

    private function takeOffAction(): Action
    {
        return Action::make('takeOff')
            ->label(__('capell-admin::button.remove'))
            ->extraAttributes(['aria-label' => $this->nameForReading((string) __('capell-admin::button.remove'))])
            ->link()
            ->color('danger')
            ->size('sm')
            ->visible(fn (): bool => filled($this->getState()) || (bool) $this->evaluate($this->replacesAPicture))
            ->action(static function (PictureFromMediaSelect $component): void {
                if (blank($component->getState())) {
                    $component->evaluate($component->takeOffUsing);

                    return;
                }

                // An older picture behind this one is not in sight, so it stays, and shows again.
                $component->state(null);
                $component->callAfterStateUpdated();
            });
    }

    /** @param  array<string, mixed>  $data */
    private function use(array $data): void
    {
        abort_unless(self::isOffered($this->makeGetUtility(), $this->ownerOfPicture()), 403);

        // A file that somebody took the trouble to add is the one they want, also with a card still chosen.
        $file = $data['file'] ?? null;
        $field = $file instanceof TemporaryUploadedFile ? 'file' : 'selection';
        $chosen = $file instanceof TemporaryUploadedFile ? $this->addToMedia($file) : $data['selection'] ?? null;

        if (blank($chosen)) {
            $this->refuse($field, (string) __('capell-admin::media_usage.picker_choose_first'));
        }

        if (! $this->nameOf($chosen) instanceof HtmlString) {
            $this->refuse($field, (string) __('capell-admin::media_usage.from_media_refused'));
        }

        $this->state((int) $chosen)->callAfterStateUpdated();
    }

    private function addToMedia(TemporaryUploadedFile $file): int
    {
        $uploader = UploadSiteMediaAction::make();

        try {
            $batch = $uploader->prepareFormSubmission(SiteAccess::current()->query(Site::class)->findOrFail($this->siteId()), [$file]);
        } catch (ValidationException $validationException) {
            $this->refuse('file', (string) collect($validationException->errors())->flatten()->first());
        }

        try {
            $uploader->storeTemporaryUpload($batch->id, $file);
        } catch (Throwable $throwable) {
            // The batch notes what went wrong, and the next step tries once more.
            report($throwable);
        }

        $stored = $uploader->retry($batch->id)->files[0]->mediaId ?? null;

        return $stored ?? $this->refuse('file', (string) __('capell-admin::media_usage.picker_upload_failed'));
    }

    /** Keeps the window open and says why under the field. */
    private function refuse(string $field, string $reason): never
    {
        $livewire = $this->getLivewire();
        $window = $livewire instanceof HasActions && property_exists($livewire, 'mountedActions') && is_array($livewire->mountedActions)
            ? array_key_last($livewire->mountedActions)
            : null;

        throw ValidationException::withMessages([($window === null ? '' : 'mountedActions.' . $window . '.data.') . $field => $reason]);
    }
}
