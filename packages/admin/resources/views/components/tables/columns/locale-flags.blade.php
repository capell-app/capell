@php
    use Capell\Admin\Contracts\Support\FlagIconRenderer;
    use Capell\Core\Models\Language;
    use Filament\Support\Enums\Alignment;

    $record = $getRecord();

    /* @var class-string<\Capell\Core\Models\Language> $model */
    $model = Language::class;

    $name = $getName();

    // A model may keep its list of languages as text or hand it over as a list.
    $locales = $record->translated_locales;
    $locales = is_string($locales) ? json_decode($locales, true) : $locales;

    $languages = $model::whereIn('code', collect($locales))->ordered()->get();
    $flagIconRenderer = app(FlagIconRenderer::class);
@endphp

<div
    {{
    $attributes->merge($getExtraAttributes())->class([
        'filament-tables-language-flags-column flex items-center gap-2',
        'px-4 py-3' => ! $isInline(),
        match ($getAlignment()) {
            Alignment::Left => 'justify-start',
            Alignment::Center => 'justify-center',
            Alignment::Right => 'justify-end',
            default => null,
        },
    ])
}}
>
    @foreach ($languages as $language)
        @if ($language->flag)
            {!!
                $flagIconRenderer->render(
                    $language->flag,
                    $language->name,
                    attributes: ['x-tooltip.raw' => e($language->name)],
                )
            !!}
        @else
            {{ $language->locale }}
        @endif
    @endforeach
</div>
