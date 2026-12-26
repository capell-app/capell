<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Models\Language;
use Capell\Core\Support\Locale\UsualLocale;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Locale;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static Collection<int, Language> run(array<int, string> $codes)
 */
class CreateDefaultLanguagesAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  array<int, string>  $codes
     * @return Collection<int, Language>
     */
    public function handle(array $codes): Collection
    {
        /** @var class-string<Language> $model */
        $model = Language::class;

        $languages = new Collection;

        $hasDefault = $model::query()->default()->exists();

        $defaultCode = null;

        if (! $hasDefault) {
            $defaultCode = in_array('en', $codes, true) ? 'en' : $codes[0];
        }

        foreach ($codes as $code) {
            $languages->push($this->create($code, $code === $defaultCode));
        }

        return $languages;
    }

    /**
     * Two processes can both find no default and both create theirs as the default. The database refuses the
     * second default (see the languages default_marker index), so the later one becomes an ordinary language.
     */
    private function create(string $code, bool $default): Language
    {
        try {
            return DB::transaction(fn (): Language => $this->firstOrCreate($code, $default));
        } catch (UniqueConstraintViolationException $uniqueConstraintViolationException) {
            // A locking read sees the other process's committed default even inside an older snapshot.
            throw_unless($default && Language::query()->default()->lockForUpdate()->value('id') !== null, $uniqueConstraintViolationException);

            return $this->firstOrCreate($code, false);
        }
    }

    private function firstOrCreate(string $code, bool $default): Language
    {
        if ($code === 'en') {
            return CreateDefaultLanguageAction::run($default);
        }

        return Language::query()->firstOrCreate(['code' => $code], [
            'flag' => $code,
            'locale' => $this->localeFor($code),
            'name' => $this->nameFor($code),
            'default' => $default,
        ]);
    }

    /** A language without one likely country keeps its plain code: sv_SV would be Swedish in El Salvador. */
    private function localeFor(string $code): string
    {
        return UsualLocale::of($code) ?? $code;
    }

    private function nameFor(string $code): string
    {
        $name = Locale::getDisplayLanguage($code, 'en');

        return is_string($name) ? Str::headline($name) : Str::upper($code);
    }
}
