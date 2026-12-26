<?php

declare(strict_types=1);

namespace Capell\Frontend\Data;

use Capell\Core\Contracts\PublicRenderData;
use Capell\Core\Support\Locale\LanguageFallback;
use Capell\Frontend\Enums\VisitorLanguageDetection;
use Illuminate\Support\Facades\Lang;
use Locale;
use Spatie\LaravelData\Data;

final class PublicLanguageSuggestionData extends Data implements PublicRenderData
{
    /** @param list<array{tag: string, name: string, direction: string}> $languages */
    public function __construct(
        public readonly VisitorLanguageDetection $mode,
        public readonly string $pageTag,
        public readonly string $pageLanguageName,
        public readonly array $languages,
    ) {}

    /** The installer names languages in English. Such a name follows the sentence it stands in; any other name stays. */
    public function nameIn(string $sentenceTag, string $tag, string $name): string
    {
        $translated = array_any(
            LanguageFallback::chain($sentenceTag),
            static fn (string $locale): bool => Lang::hasForLocale('capell-frontend::languages.suggestion_message', $locale),
        );

        return $translated && $name === Locale::getDisplayLanguage($tag, 'en')
            ? (string) Locale::getDisplayLanguage($tag, $sentenceTag)
            : $name;
    }
}
