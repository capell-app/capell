<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Activity\Readable;

use Capell\Admin\Contracts\Activity\NamesChangedFields;
use Illuminate\Support\Str;

/**
 * The labels of the form for the fields of a record, in the order an editor thinks of them: words, then
 * settings, then search. Packages add theirs with {@see NamesChangedFields}.
 */
final class ChangedFieldNames
{
    private const string LANGUAGE_PREFIX = 'translations.';

    /** @var array<string, string> */
    private const array WORDS = [
        'translations.title' => 'capell-admin::form.title',
        'translations.meta.title_html' => 'capell-admin::form.formatted_heading',
        'translations.content' => 'capell-admin::form.content',
    ];

    /** @var array<string, string> */
    private const array MORE_WORDS = [
        'translations.meta.summary' => 'capell-admin::form.summary',
        'translations.meta.label' => 'capell-admin::form.label',
        'translations.meta.link_text' => 'capell-admin::form.link_text',
    ];

    /** @var array<string, string> */
    private const array SETTINGS = [
        'name' => 'capell-admin::form.name',
        'image' => 'capell-admin::form.image',
        'image_id' => 'capell-admin::form.image',
        'meta.image' => 'capell-admin::form.image',
        'meta.image_id' => 'capell-admin::form.image',
        'meta.image_media_id' => 'capell-admin::form.image',
        'meta.logo_media_id' => 'capell-admin::form.logo',
        'meta.logo_inverted_media_id' => 'capell-admin::form.logo_inverted',
        'meta.logo_id' => 'capell-admin::form.logo',
        'meta.logo_inverted_id' => 'capell-admin::form.logo_inverted',
        'admin.image' => 'capell-admin::form.preview_image',
        'layout_id' => 'capell-admin::form.layout',
        'theme_id' => 'capell-admin::form.theme',
        'pageUrls' => 'capell-admin::form.web_address',
        'visible_from' => 'capell-admin::form.visible_from',
        'visible_until' => 'capell-admin::form.visible_until',
        'parent_id' => 'capell-admin::form.parent_page',
        'blueprint_id' => 'capell-admin::form.page_type',
        'site_id' => 'capell-admin::form.site',
        'language_id' => 'capell-admin::form.language',
        'order' => 'capell-admin::form.order',
        'status' => 'capell-admin::form.status',
        'default' => 'capell-admin::form.default',
        'group' => 'capell-admin::form.group',
        'meta.business_name' => 'capell-admin::form.business_name',
        'meta.email' => 'capell-admin::form.email',
        'meta.phone' => 'capell-admin::form.phone',
        'meta.contact_page_id' => 'capell-admin::form.contact_page',
        'meta.brand_color' => 'capell-admin::form.brand_color',
        'meta.twitter' => 'capell-admin::form.twitter_handle',
    ];

    /** @var array<string, string> */
    private const array SEARCH = [
        'translations.meta.title' => 'capell-admin::form.meta_title.label',
        'translations.meta.keywords' => 'capell-admin::form.meta_keywords.label',
        'translations.meta.description' => 'capell-admin::form.meta_description.label',
        'meta.canonical_page_id' => 'capell-admin::form.canonical_page',
    ];

    /** @var array<string, string> Named, but nothing an editor looks for. */
    private const array TECHNICAL = [
        'key' => 'capell-admin::form.key',
        'content_structure_override' => 'capell-admin::form.content_structure',
        'meta.cache_time' => 'capell-admin::form.cache_time',
        'meta.cache_frequency' => 'capell-admin::form.cache_frequency',
        'meta.url_params' => 'capell-admin::form.url_params',
        'meta.master_file' => 'capell-admin::form.master_file',
        'meta.layout_file' => 'capell-admin::form.layout_file',
    ];

    /** Keys that hold a number, a class or a moment that means nothing to an editor. */
    private const string TECHNICAL_KEY = '/(^|_)(id|ids|uuid|key|hash|component|class|version|by|at|type)$/';

    /** @var array<string, array<string, string>> */
    private array $names = [];

    /** @return array<string, string> path => label, in the order to show them */
    public function for(string $modelClass): array
    {
        return $this->names[$modelClass] ??= $this->build($modelClass);
    }

    public function label(string $modelClass, string $path): string
    {
        return $this->for($modelClass)[$path] ?? $this->technicalLabel($path) ?? $this->labelFromKey($path);
    }

    public function isNamed(string $modelClass, string $path): bool
    {
        return isset($this->for($modelClass)[$path]);
    }

    public function isTechnical(string $path): bool
    {
        return isset(self::TECHNICAL[$path])
            || $path === 'admin'
            || str_starts_with($path, 'admin.')
            || preg_match(self::TECHNICAL_KEY, Str::afterLast($path, '.')) === 1;
    }

    /** Whether each language has its own value of the field. */
    public function isPerLanguage(string $path): bool
    {
        return str_starts_with($path, self::LANGUAGE_PREFIX);
    }

    /** @return array<string, string> */
    private function build(string $modelClass): array
    {
        $words = [];
        $settings = [];

        foreach (app()->tagged(NamesChangedFields::TAG) as $names) {
            if (! $names instanceof NamesChangedFields) {
                continue;
            }

            foreach ($names->changedFieldNames($modelClass) as $path => $label) {
                if ($this->isPerLanguage($path)) {
                    $words[$path] = $label;
                } else {
                    $settings[$path] = $label;
                }
            }
        }

        // What Core names itself keeps its place and its label.
        return [
            ...$this->translated(self::WORDS),
            ...array_diff_key($words, self::MORE_WORDS, self::SEARCH, self::WORDS),
            ...$this->translated(self::MORE_WORDS),
            ...$this->translated(self::SETTINGS),
            ...array_diff_key($settings, self::SETTINGS, self::SEARCH),
            ...$this->translated(self::SEARCH),
        ];
    }

    /**
     * @param  array<string, string>  $keys
     * @return array<string, string>
     */
    private function translated(array $keys): array
    {
        return array_map(static fn (string $key): string => (string) __($key), $keys);
    }

    private function technicalLabel(string $path): ?string
    {
        return isset(self::TECHNICAL[$path]) ? (string) __(self::TECHNICAL[$path]) : null;
    }

    private function labelFromKey(string $path): string
    {
        $words = Str::lower(Str::headline(Str::afterLast($path, '.')));

        return Str::ucfirst(Str::length($words) > 3 ? Str::replaceEnd(' id', '', $words) : $words);
    }
}
