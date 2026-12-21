@php
    use Capell\Admin\Contracts\Support\FlagIconRenderer;
    use Filament\Support\Enums\Alignment;

    $record = $getRecord();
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
    @if (property_exists($record, 'language'))
        @if ($record->language->flag)
            {!!
                $flagIconRenderer->render(
                    $record->language->flag,
                    $record->language->name,
                    attributes: ['x-tooltip.raw' => e($record->language->name)],
                )
            !!}
        @else
            {{ $record->language->name }}
        @endif
    @elseif ($record->translations)
        @php
            // Each flag carries the language's status against the site's default language, from rows the list
            // already loaded, so a longer list runs no more queries.
            $translations = $record->translations;
            $siteLanguageId = $record instanceof \Illuminate\Database\Eloquent\Model && $record->relationLoaded('site') ? $record->site?->language_id : null;
            $defaultTranslation = $siteLanguageId === null ? null : $translations->firstWhere('language_id', $siteLanguageId);
            $statusResolver = app(\Capell\Admin\Actions\Translations\ResolveTranslationBoardStatusAction::class);
        @endphp
        @foreach ($translations as $translation)
            @php
                $language = $translation->language;
                $status = $defaultTranslation === null ? null : $statusResolver->handle($translation, $defaultTranslation);
                $needsLook = $status !== null && $status !== \Capell\Admin\Enums\TranslationBoardStatus::Done;
                $tooltip = $status === null ? $language->name : $language->name.': '.$status->label();
            @endphp
            <span
                @class(['inline-flex items-center rounded-sm', 'ring-2 ring-warning-500' => $needsLook])
                data-translation-status="{{ $status?->value }}"
                x-tooltip.raw="{{ e($tooltip) }}"
            >
                @if ($language->flag)
                    {!! $flagIconRenderer->render($language->flag, $language->name) !!}
                @else
                    {{ $language->name }}
                @endif
            </span>
        @endforeach
    @endif
</div>
