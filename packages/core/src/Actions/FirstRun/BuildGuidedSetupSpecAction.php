<?php

declare(strict_types=1);

namespace Capell\Core\Actions\FirstRun;

use Capell\Core\Actions\ValidateSiteSpecAction;
use Capell\Core\Data\FirstRun\GuidedSetupInputData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecData;
use Capell\Core\Data\SiteSpec\CapellSiteSpecPageData;
use Capell\Core\Data\SiteSpec\SiteSpecPresetData;
use Capell\Core\Enums\FirstRun\GuidedSetupTrack;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Core\Support\SiteSpec\SiteSpecApplierRegistry;
use Capell\Core\Support\SiteSpec\SiteSpecPresetRegistry;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;
use LogicException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Turns what a person told guided setup into a private SiteSpec: the chosen preset with their
 * name, one-line description, theme, colour and page choices laid over it. Guided setup applies
 * the result through the same SiteSpec path as an import, so it never writes content itself.
 */
final class BuildGuidedSetupSpecAction
{
    use AsFake;
    use AsObject;

    public const string HOME_SLUG = 'home';

    /** The SiteSpec package data key the Form Builder extension applies. */
    public const string FORMS_KEY = 'forms';

    /** The one page the developer track creates, from Core's developer sample. */
    public const string DEVELOPER_SAMPLE_SLUG = 'sample-page';

    /** Stands for the site's name in a page set's home page. */
    private const string SITE_NAME_TOKEN = ':site';

    public function __construct(
        private readonly SiteSpecPresetRegistry $presets,
        private readonly SiteSpecApplierRegistry $appliers,
    ) {}

    /**
     * The developer track's spec: the home page and one private sample page. It is kept out of the preset
     * registry so it is never offered as a type of business.
     */
    public static function developerSample(): SiteSpecPresetData
    {
        $file = dirname(__DIR__, 3) . '/resources/site-spec/developer-sample.json';
        $contents = file_get_contents($file);

        throw_if($contents === false, LogicException::class, 'Could not read the developer sample site spec.');

        try {
            $payload = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new LogicException('The developer sample site spec is not valid JSON: ' . $jsonException->getMessage(), $jsonException->getCode(), $jsonException);
        }

        return SiteSpecPresetData::from($payload);
    }

    /**
     * The addresses the site's own pages already use, beside its home page.
     *
     * @return list<string>
     */
    public static function slugsInUse(Site $site): array
    {
        return array_values($site->pages()->notHomePage()->with('translations')->get()
            ->flatMap(fn (Page $page): array => $page->translations->map(fn (Translation $translation): mixed => $translation->meta['slug'] ?? null)->all())
            ->filter(fn (mixed $slug): bool => is_string($slug) && $slug !== '')
            ->unique()
            ->all());
    }

    /** @return string|null where a link to this email address or phone number leads, or null when the text is neither */
    public static function contactLink(string $contact): ?string
    {
        if (filter_var($contact, FILTER_VALIDATE_EMAIL) !== false) {
            return 'mailto:' . $contact;
        }

        // A slash after a dialling code ("030/1234567") parts the code from the number, so it is read as a space.
        // After a whole number it often stands between two numbers: that one stays and the line is refused.
        if (preg_match('/^(\s*(?:\+|\(?0)[\d\s().-]*)\/([^\/]+)$/', $contact, $parts) === 1
            && strlen((string) preg_replace('/\D/', '', $parts[1])) <= 6) {
            $contact = $parts[1] . ' ' . $parts[2];
        }

        // "+44 (0)20 …" is dialled without the zero in brackets.
        $number = (string) preg_replace(['/^(\+\d+\s*)\(0\)/', '/[\s().-]/'], ['$1', ''], $contact);

        return preg_match('/^\+?\d{6,15}$/', $number) === 1 ? 'tel:' . $number : null;
    }

    /**
     * The home page setup would write today from the answers kept on the site, so a site set up before an update
     * gets today's text. Null when its page set is no longer installed.
     */
    public function homePageFromAnswers(Site $site): ?CapellSiteSpecPageData
    {
        $answers = (array) data_get($site->meta, 'guided_setup', []);
        $contact = $answers['public_contact'] ?? null;

        try {
            return $this->handle(new GuidedSetupInputData(
                presetKey: (string) ($answers['preset_key'] ?? ''),
                siteName: (string) $site->name,
                tagline: (string) ($answers['tagline'] ?? ''),
                track: GuidedSetupTrack::tryFrom((string) ($answers['track'] ?? '')) ?? GuidedSetupTrack::Business,
                publicContact: is_string($contact) ? $contact : null,
            ), $site)->pages[0] ?? null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @throws InvalidArgumentException when the preset is not registered
     * @throws ValidationException when the result is not a valid SiteSpec
     */
    public function handle(GuidedSetupInputData $input, ?Site $site = null): CapellSiteSpecData
    {
        $contactEmail = $input->contactEmail !== null && trim($input->contactEmail) !== '' ? trim($input->contactEmail) : null;

        Validator::make(
            ['contactEmail' => $contactEmail, 'publicContact' => trim((string) $input->publicContact)],
            [
                'contactEmail' => ['nullable', 'string', 'email', 'max:255'],
                'publicContact' => ['nullable', 'max:255', function (string $attribute, string $value, Closure $fail): void {
                    if (self::contactLink($value) === null) {
                        $fail('validation.email')->translate();
                    }
                }],
            ],
        )->validate();

        $preset = $input->track === GuidedSetupTrack::Developer ? self::developerSample() : $this->presets->get($input->presetKey);

        throw_if(! $preset instanceof SiteSpecPresetData, InvalidArgumentException::class, sprintf('Guided setup has no preset called [%s].', $input->presetKey));

        $payload = $preset->spec;
        $payload['site'] = [
            ...(array) ($payload['site'] ?? []),
            'name' => trim($input->siteName),
            'description' => trim($input->tagline) !== '' ? trim($input->tagline) : ($payload['site']['description'] ?? null),
        ];

        // The colour and fonts go to the theme visitors see, so without a choice it is the site's own.
        $themeKey = filled($input->themeKey) ? $input->themeKey : $site?->theme?->key;

        if (filled($themeKey)) {
            $payload['theme']['key'] = $themeKey;
        }

        if ($input->primaryColour !== null && $input->primaryColour !== '') {
            $payload['theme']['colors'] = [...(array) ($payload['theme']['colors'] ?? []), 'primary' => $input->primaryColour];
        }

        if (filled($input->typePairing)) {
            $payload['theme']['typePairing'] = $input->typePairing;
        }

        if (filled($input->lookPreset)) {
            $payload['theme']['preset'] = $input->lookPreset;
        }

        // Write in the language the site was installed in, so the preset applies to any site language.
        $language = $site?->language;

        if ($language instanceof Language) {
            $payload['language'] = [
                'code' => $language->code,
                'name' => $language->name,
                'locale' => $language->locale,
                'flag' => $language->flag,
                'default' => true,
            ];
        }

        $homeSlug = $this->existingHomeSlug($site, $language);

        // The developer track always makes the sample page and nothing else, whatever the browser sent.
        // A page the site already has is never written over, so it is left out of what setup makes.
        $wanted = [self::HOME_SLUG, ...array_diff(
            $input->track === GuidedSetupTrack::Developer ? [self::DEVELOPER_SAMPLE_SLUG] : $input->pageSlugs,
            $site instanceof Site ? self::slugsInUse($site) : [],
        )];
        $payload['pages'] = array_values(array_filter(
            (array) ($payload['pages'] ?? []),
            static fn (mixed $page): bool => is_array($page) && in_array($page['slug'] ?? null, $wanted, true),
        ));
        $payload['pages'] = array_map(
            fn (array $page): array => data_get($page, 'slug') === self::HOME_SLUG ? $this->homePage($page, $input, $homeSlug) : $page,
            $payload['pages'],
        );

        $payload['navigations'] = array_map(
            static fn (mixed $navigation): mixed => is_array($navigation) && is_array($navigation['pageSlugs'] ?? null)
                ? [...$navigation, 'pageSlugs' => array_values(array_intersect($navigation['pageSlugs'], $wanted))]
                : $navigation,
            (array) ($payload['navigations'] ?? []),
        );
        // Navigation belongs to the Navigation extension; without it the menu is left out rather than failing the setup.
        if (! $this->appliers->has('navigation')) {
            $payload['navigations'] = [];
        }

        $payload['packageData'] = $this->packageData((array) ($payload['packageData'] ?? []), $wanted, $contactEmail);

        if ($payload['packageData'] === []) {
            unset($payload['packageData']);
        }

        $payload['initialVisibility'] = 'private';
        $payload['acknowledgePublic'] = false;

        $validation = ValidateSiteSpecAction::run($payload, [], [], []);

        if (! $validation['valid'] || ! $validation['spec'] instanceof CapellSiteSpecData) {
            throw ValidationException::withMessages($validation['errors']);
        }

        return $validation['spec'];
    }

    /**
     * The home page visitors see once the site is published: the page set's finished text with the site's name in
     * it, the person's own line, when they gave one, under the name and in search results, and last how to reach
     * the business, when they said how.
     *
     * @param  array<array-key, mixed>  $page
     * @return array<array-key, mixed>
     */
    private function homePage(array $page, GuidedSetupInputData $input, ?string $homeSlug): array
    {
        $name = trim($input->siteName);
        $line = trim($input->tagline);
        $contact = trim((string) $input->publicContact);
        $meta = (array) ($page['meta'] ?? []);

        foreach (['title', 'description'] as $field) {
            if (is_string($page[$field] ?? null)) {
                $page[$field] = str_replace(self::SITE_NAME_TOKEN, $name, $page[$field]);
            }
        }

        foreach ((array) ($page['sections'] ?? []) as $index => $section) {
            if (is_array($section) && is_string($section['content'] ?? null)) {
                $page['sections'][$index]['content'] = str_replace(self::SITE_NAME_TOKEN, e($name), $section['content']);
            }
        }

        $link = self::contactLink($contact);
        $last = array_key_last((array) ($page['sections'] ?? []));

        if ($link !== null && is_string($page['sections'][$last]['content'] ?? null)) {
            $page['sections'][$last]['content'] .= sprintf(
                '<p>%s <a href="%s">%s</a></p>',
                str_starts_with($link, 'mailto:') ? 'Email us at' : 'Call us on',
                e($link),
                e($contact),
            );
        }

        if ($line !== '') {
            $page['description'] = $line;
            $meta['hero'] = '<p>' . e($line) . '</p>';
        }

        // The installer's own home page is reused, not duplicated, so the spec's home page takes its stored slug.
        if ($homeSlug !== null) {
            $meta['slug'] = $homeSlug;
        }

        return $meta === [] ? $page : [...$page, 'meta' => $meta];
    }

    /**
     * Keeps only the package data an installed extension can apply, so a preset that offers a contact
     * form still applies on a site without the Form Builder extension. A form is kept only when the
     * page it belongs on is being created, and it sends its messages to the address the person gave.
     *
     * @param  array<array-key, mixed>  $packageData
     * @param  list<string>  $wanted
     * @return array<string, array<array-key, mixed>>
     */
    private function packageData(array $packageData, array $wanted, ?string $contactEmail): array
    {
        $kept = [];

        foreach ($packageData as $key => $data) {
            if (! is_string($key)) {
                continue;
            }

            if (! is_array($data)) {
                continue;
            }

            if (! $this->appliers->has($key)) {
                continue;
            }

            if ($key === self::FORMS_KEY) {
                $data = $this->forms($data, $wanted, $contactEmail);
            }

            if ($data !== []) {
                $kept[$key] = $data;
            }
        }

        return $kept;
    }

    /**
     * @param  array<array-key, mixed>  $forms
     * @param  list<string>  $wanted
     * @return list<array<array-key, mixed>>
     */
    private function forms(array $forms, array $wanted, ?string $contactEmail): array
    {
        $kept = [];

        foreach ($forms as $form) {
            if (! is_array($form)) {
                continue;
            }

            $page = $form['placeOnPage'] ?? null;

            if (is_string($page) && ! in_array($page, $wanted, true)) {
                continue;
            }

            $kept[] = $contactEmail === null ? $form : [...$form, 'notify' => $contactEmail];
        }

        return $kept;
    }

    private function existingHomeSlug(?Site $site, ?Language $language): ?string
    {
        if (! $site instanceof Site || ! $language instanceof Language) {
            return null;
        }

        $home = $site->pages()->homePage()->with('translations')->orderBy('id')->first();
        $translation = $home?->translations->firstWhere('language_id', $language->getKey());
        $slug = $translation?->meta['slug'] ?? null;

        return is_string($slug) && $slug !== '' ? $slug : null;
    }
}
