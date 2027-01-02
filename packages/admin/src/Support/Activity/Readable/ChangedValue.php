<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Activity\Readable;

use Capell\Core\Actions\Content\ExtractTextContentAction;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Dates\DisplayDate;
use Capell\Core\Support\Media\MediaModel;
use Capell\Core\Support\Permissions\SiteAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Throwable;

/** What a stored value says to a person: text without tags, the name of a record instead of its number, a date. */
final class ChangedValue
{
    /** @var list<string> numbers of Core's own Media, also where a package brings a library that counts from 1 as well */
    private const array PICTURES_IN_MEDIA = ['meta.image_media_id', 'meta.logo_media_id', 'meta.logo_inverted_media_id'];

    /** @var array<string, class-string<Model>> the record a field points to */
    private const array RECORDS = [
        'layout_id' => Layout::class,
        'blueprint_id' => Blueprint::class,
        'theme_id' => Theme::class,
        'site_id' => Site::class,
        'language_id' => Language::class,
        'parent_id' => Page::class,
        'meta.canonical_page_id' => Page::class,
        'meta.contact_page_id' => Page::class,
        'image_id' => Media::class,
        'meta.image_id' => Media::class,
        'meta.logo_id' => Media::class,
        'meta.logo_inverted_id' => Media::class,
    ];

    /**
     * Markup that holds words and nothing else, so that it is nothing without them: paragraphs, headings, lists and
     * line breaks, whatever their alignment. Any other tag shows, loads or links to something without a word in it,
     * and so does one that is told more, such as an address.
     */
    private const string HOLDS_ONLY_WORDS = '~^(?:[\s\x{00A0}]++|&(?:nbsp|\#0*160|\#x0*a0);|</?(?:p|br|div|span|h[1-6]|ul|ol|li|blockquote|strong|em|b|i|u|s)(?:\s+(?:class|style|dir|lang)="[^"]*")*\s*/?>)*+$~iu';

    /** @var array<string, string> */
    private array $recordNames = [];

    /** Nothing, however it was stored: no value, an empty text or list, or a paragraph without words. */
    public function isEmpty(mixed $value): bool
    {
        if (is_array($value)) {
            return array_all($value, $this->isEmpty(...));
        }

        if (! is_string($value)) {
            return $value === null;
        }

        $text = trim($value);

        if (in_array($text, ['', '[]', '{}'], true)) {
            return true;
        }

        return str_starts_with($text, '<') && preg_match(self::HOLDS_ONLY_WORDS, $text) === 1;
    }

    public function isSame(mixed $before, mixed $after): bool
    {
        return json_encode($this->comparable($before)) === json_encode($this->comparable($after));
    }

    public function isDate(string $path): bool
    {
        return in_array($path, ['visible_from', 'visible_until'], true);
    }

    public function date(mixed $value): string
    {
        try {
            return is_string($value) ? DisplayDate::dateTime(CarbonImmutable::parse($value)) : '';
        } catch (Throwable) {
            return '';
        }
    }

    public function text(string $path, mixed $value): string
    {
        if ($this->isEmpty($value)) {
            return '';
        }

        if (is_bool($value)) {
            return (string) ($value ? __('capell-admin::generic.yes') : __('capell-admin::generic.no'));
        }

        if (in_array($path, self::PICTURES_IN_MEDIA, true) && is_numeric($value)) {
            return $this->recordNames[$path . ':' . $value] ??= $this->nameOf($this->records(Media::class)->whereKey((int) $value)->first());
        }

        if (isset(self::RECORDS[$path]) && is_numeric($value)) {
            return $this->recordName(self::RECORDS[$path], (int) $value);
        }

        return is_string($value) || is_array($value)
            ? ExtractTextContentAction::run($value, decode: true)
            : (string) $value;
    }

    /** As it is stored, cut to a line, for the technical details. */
    public function raw(mixed $value): string
    {
        if ($this->isEmpty($value)) {
            return '';
        }

        return Str::limit(is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 160);
    }

    /** @param  class-string<Model>  $model */
    private function recordName(string $model, int $key): string
    {
        return $this->recordNames[$model . ':' . $key] ??= $this->findRecordName($model, $key);
    }

    /** @param  class-string<Model>  $model */
    private function findRecordName(string $model, int $key): string
    {
        return $this->nameOf($model === Media::class ? $this->picture($key) : $this->records($model)->whereKey($key)->first());
    }

    private function nameOf(?Model $record): string
    {
        foreach (['name', 'title', 'file_name'] as $attribute) {
            $name = $record?->getAttribute($attribute);

            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        // Deleted since, or of a site this person may not see. The list must not tell which.
        return (string) __('capell-admin::event-sourcing.record_not_available');
    }

    /** The number of a picture belongs to the library that is in use, which may be that of a package. */
    private function picture(int $key): ?Model
    {
        if (is_a(MediaModel::class(), Media::class, true)) {
            return $this->records(Media::class)->whereKey($key)->first();
        }

        $picture = MediaModel::query()->whereKey($key)->first();

        return $picture instanceof Model && Gate::allows('view', $picture) ? $picture : null;
    }

    /**
     * Records of a site are named only to somebody who may open them. Page types, themes and languages are shared.
     *
     * @param  class-string<Model>  $model
     * @return Builder<covariant Model>
     */
    private function records(string $model): Builder
    {
        return match ($model) {
            Blueprint::class => Blueprint::query(),
            Theme::class => Theme::query(),
            Language::class => Language::query(),
            default => SiteAccess::current()->query($model),
        };
    }

    /** Without what is empty, in one order of keys, and a number the same as its text: a form sends "5" for 5. */
    private function comparable(mixed $value): mixed
    {
        if ($this->isEmpty($value)) {
            return null;
        }

        if (! is_array($value)) {
            return is_scalar($value) ? (string) $value : $value;
        }

        $comparable = array_filter(array_map($this->comparable(...), $value), static fn (mixed $item): bool => $item !== null);

        if (array_is_list($value)) {
            return array_values($comparable);
        }

        ksort($comparable);

        return $comparable;
    }
}
