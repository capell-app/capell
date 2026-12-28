<?php

declare(strict_types=1);

namespace Capell\Core\Support\Content;

use Capell\Core\Enums\HtmlSanitizerProfile;
use Capell\Core\Support\Security\PublicHtmlSanitizer;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Override;
use Stringable;

/**
 * The big heading (h1) of a page: its plain words and, where the page has one, the same heading with a little
 * formatting. Every place that prints a page's title as its h1 prints it with {@see self::show()}. Everywhere else
 * (browser tab, menus, lists, search, feeds, mails) the plain title is used and this class is not.
 *
 * The formatted heading stands in the translation's `meta`, beside the plain words it belongs to: `title_html` beside
 * the title, `hero_title_html` beside `hero_title`. It is cleaned when a translation is saved, whoever saves it, and
 * again each time it is shown, so a value that reached the database another way is no less safe.
 */
final readonly class PageHeading implements Stringable
{
    /** The formatted form of the page's title. */
    public const string TITLE_KEY = 'title_html';

    /** The formatted form of `hero_title`, the heading of its own a page can have in its hero. */
    public const string HERO_TITLE_KEY = 'hero_title_html';

    /** Room for the 255 characters of a title and the tags around them. */
    public const int MAX_LENGTH = 1000;

    /** @var list<string> */
    public const array TAGS = ['em', 'strong', 'b', 'i', 'br', 'sub', 'sup', 'small', 'mark'];

    private function __construct(public ?string $words, private ?string $html) {}

    /**
     * The plain words. A theme with a content view of its own that has no `heading` prints whatever it is handed as an
     * attribute, and must go on showing the page.
     */
    #[Override]
    public function __toString(): string
    {
        return (string) $this->words;
    }

    /** The heading of the page: a hero heading of its own where it has one, otherwise its title. */
    public static function of(mixed $translation): self
    {
        $own = self::ofHero($translation);

        return $own->words !== null ? $own : self::ofTitle($translation);
    }

    /** The page's title, for a place that shows the title whatever the hero says. */
    public static function ofTitle(mixed $translation): self
    {
        return new self(self::text(data_get($translation, 'title')), self::text(data_get($translation, 'meta.' . self::TITLE_KEY)));
    }

    /** The hero heading of its own. Without one it has no words, and nothing to show. */
    public static function ofHero(mixed $translation): self
    {
        $words = self::text(data_get($translation, 'meta.hero_title'));

        return new self($words, $words === null ? null : self::text(data_get($translation, 'meta.' . self::HERO_TITLE_KEY)));
    }

    /**
     * What to print between the tags of the h1: the formatted heading, or the plain words, which Blade escapes.
     *
     * @param  self|null  $heading  null where the words are not the page's own, such as a widget's title
     * @param  string|null  $words  the plain words as this place shows them
     * @param  array<array-key, mixed>  $variables  what `:site`, `:title` and the like stand for on this page
     */
    public static function show(?self $heading, ?string $words, array $variables = []): Htmlable|string
    {
        return $heading?->formatted($variables) ?? (string) $words;
    }

    /**
     * The heading with only what is allowed in it, or null when no words are left.
     */
    public static function clean(mixed $html): ?string
    {
        if (! is_string($html)) {
            return null;
        }

        $clean = trim(resolve(PublicHtmlSanitizer::class)->sanitize($html, HtmlSanitizerProfile::Heading));

        return self::plain($clean) === '' ? null : $clean;
    }

    /**
     * The one door for everything that is stored: the page form, an import, the API and an assistant.
     *
     * @param  array<array-key, mixed>  $meta
     * @return array<array-key, mixed>
     */
    public static function cleanMeta(array $meta): array
    {
        foreach ([self::TITLE_KEY, self::HERO_TITLE_KEY] as $key) {
            if (! array_key_exists($key, $meta)) {
                continue;
            }

            $clean = self::clean($meta[$key]);

            if ($clean === null) {
                unset($meta[$key]);
            } else {
                $meta[$key] = $clean;
            }
        }

        return $meta;
    }

    /** Whether it is longer than a heading may be, once only what is allowed is left in it. */
    public static function isTooLong(mixed $html): bool
    {
        return mb_strlen((string) self::clean($html)) > self::MAX_LENGTH;
    }

    /** What to say about a heading that is too long, in the page form and to whoever else saves one. */
    public static function tooLongMessage(): string
    {
        return (string) __('capell-core::message.formatted_heading_too_long', ['max' => self::MAX_LENGTH]);
    }

    /**
     * The same limit as in the page form for an import, the API and an assistant. A heading that was stored before stays.
     *
     * @param  array<array-key, mixed>  $meta
     * @param  array<array-key, mixed>  $stored
     *
     * @throws ValidationException
     */
    public static function refuseTooLong(array $meta, array $stored = []): void
    {
        foreach ([self::TITLE_KEY, self::HERO_TITLE_KEY] as $key) {
            if (($meta[$key] ?? null) !== ($stored[$key] ?? null) && self::isTooLong($meta[$key] ?? null)) {
                throw ValidationException::withMessages(['meta.' . $key => self::tooLongMessage()]);
            }
        }
    }

    /** What the heading would look like, for somebody who is still typing it. */
    public static function preview(mixed $html): HtmlString
    {
        return new HtmlString(self::clean($html) ?? '');
    }

    /** Whether it is these plain words and nothing more, so there is no formatting to keep. */
    public static function isPlain(?string $html, string $words): bool
    {
        return $html === null || (! str_contains($html, '<') && self::plain($html) === Str::squish($words));
    }

    /** Whether the formatted heading says something else than these plain words. */
    public static function differs(mixed $html, ?string $words): bool
    {
        $clean = self::clean($html);

        return $clean !== null && self::plain($clean) !== Str::squish((string) $words);
    }

    /** This heading where it has a formatted form, otherwise null, so that a view is handed nothing it did not get before. */
    public function ifFormatted(): ?self
    {
        return $this->html === null ? null : $this;
    }

    /**
     * @param  array<array-key, mixed>  $variables
     */
    public function formatted(array $variables = []): ?HtmlString
    {
        if ($this->html === null || $this->words === null) {
            return null;
        }

        // Cleaned after the words are filled in, so nothing a variable holds can add markup of its own.
        $clean = self::clean($this->withVariables($this->html, $variables));

        return $clean === null ? null : new HtmlString($clean);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function plain(string $cleanHtml): string
    {
        return Str::squish(html_entity_decode(strip_tags(str_replace('<br>', ' ', $cleanHtml)), ENT_QUOTES | ENT_HTML5));
    }

    /**
     * @param  array<array-key, mixed>  $variables
     */
    private function withVariables(string $html, array $variables): string
    {
        $replacements = [];

        foreach ($variables as $name => $value) {
            if (! is_scalar($value)) {
                continue;
            }

            $name = (string) $name;
            $value = (string) $value;
            $replacements[':' . $name] = e($value);
            $replacements[':' . Str::ucfirst($name)] = e(Str::ucfirst($value));
            $replacements[':' . Str::upper($name)] = e(Str::upper($value));
        }

        // strtr() takes the longest name first.
        return $replacements === [] ? $html : strtr($html, $replacements);
    }
}
