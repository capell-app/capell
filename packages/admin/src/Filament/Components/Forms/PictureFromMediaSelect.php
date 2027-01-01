<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Support\Media\MediaDisplay;
use Capell\Core\Enums\MediaConversionEnum;
use Capell\Core\Models\Media;
use Capell\Core\Support\Media\PictureInMedia;
use Capell\Core\Support\Media\VisitorMedia;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * Chooses a picture that the record's site keeps in Media. The record names that one picture, so there is no copy, and
 * replacing it in Media changes it wherever it is used.
 */
final class PictureFromMediaSelect extends Select
{
    private const int SHOWN_AT_ONCE = 50;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('capell-admin::media_usage.from_media'))
            ->placeholder(__('capell-admin::media_usage.from_media_placeholder'))
            ->helperText(__('capell-admin::media_usage.from_media_help'))
            ->searchable()
            // Each entry is the picture and its name. A name is escaped where the entry is made.
            ->allowHtml()
            ->live()
            ->options(fn (Get $get): array => $this->pictures($this->siteId($get)))
            ->getSearchResultsUsing(fn (string $search, Get $get): array => $this->pictures($this->siteId($get), $search))
            // Without a name the value is refused, so a number that was sent and not offered cannot be saved.
            ->getOptionLabelUsing(fn (mixed $value, Get $get): ?string => $this->nameOf($value, $this->siteId($get)))
            ->validationMessages(['in' => __('capell-admin::media_usage.from_media_refused')]);
    }

    /** The picture that the field holds, for a preview beside it. Nothing for one this person or a visitor may not see. */
    public static function previewUrl(mixed $state): string
    {
        $picture = self::find($state);

        return $picture instanceof Media && $picture->isImage() && VisitorMedia::mayBeShown($picture)
            ? $picture->getAvailableUrl([MediaConversionEnum::Small->value, MediaConversionEnum::Thumbnail->value])
            : '';
    }

    private static function find(mixed $state): ?Media
    {
        return is_numeric($state) ? SiteAccess::current()->query(Media::class)->find((int) $state) : null;
    }

    /** A file from a phone is called IMG_1234, so people need to see it to choose it. */
    private function entry(Media $picture): string
    {
        // On one line, also where the page's stylesheet makes every picture a block.
        return '<span style="display:inline-flex;align-items:center;gap:0.5rem">'
            . '<img src="' . e($picture->getAvailableUrl([MediaConversionEnum::Small->value, MediaConversionEnum::Thumbnail->value])) . '" alt="" width="40" height="40" loading="lazy" style="flex:none;width:2.5rem;height:2.5rem;object-fit:cover;border-radius:0.25rem" />'
            . '<span>' . e(MediaDisplay::name($picture)) . '</span></span>';
    }

    private function siteId(Get $get): ?int
    {
        $chosen = $get('site_id');
        $record = $this->getRecord();

        return match (true) {
            is_numeric($chosen) => (int) $chosen,
            $record instanceof Model => PictureInMedia::siteOf($record),
            default => null,
        };
    }

    /** @return array<int, string> */
    private function pictures(?int $siteId, string $search = ''): array
    {
        if ($siteId === null) {
            return [];
        }

        $query = PictureInMedia::offeredTo(SiteAccess::current()->query(Media::class), $siteId);

        if ($search !== '') {
            $query->whereLike('name', '%' . addcslashes($search, '%_\\') . '%');
        }

        $pictures = [];

        foreach ($query->latest('id')->limit(self::SHOWN_AT_ONCE)->get() as $picture) {
            $pictures[(int) $picture->getKey()] = $this->entry($picture);
        }

        return $pictures;
    }

    private function nameOf(mixed $value, ?int $siteId): ?string
    {
        $picture = self::find($value);

        if ($picture instanceof Media && PictureInMedia::mayBeShownOn($picture, $siteId)) {
            return $this->entry($picture);
        }

        $record = $this->getRecord();

        // What the page had already does not stop it from being saved, such as when it moves to another site.
        if (! $record instanceof Model || ! is_numeric($value) || PictureInMedia::namedBy($record) !== (int) $value) {
            return null;
        }

        return e($picture instanceof Media ? MediaDisplay::name($picture) : (string) __('capell-admin::event-sourcing.record_not_available'));
    }
}
