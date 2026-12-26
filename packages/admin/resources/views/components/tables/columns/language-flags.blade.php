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
        {{-- Built from rows the list already loaded, so a longer list runs no more queries. --}}
        @foreach (\Capell\Admin\Actions\Translations\BuildLanguageStatusesAction::run($record->translations, $record instanceof \Illuminate\Database\Eloquent\Model && $record->relationLoaded('site') ? $record->site : null) as $language)
            <span
                @class([
                    'inline-flex items-center rounded-sm',
                    'ring-2 ring-warning-500' => $language->needsLook() && ! $language->isMissing(),
                    'opacity-50 outline-1 outline-offset-2 outline-gray-500 outline-dashed grayscale' => $language->isMissing(),
                ])
                data-translation-status="{{ $language->status?->value }}"
                x-tooltip.raw="{{ e($language->description()) }}"
            >
                @if ($language->flag)
                    {!! $flagIconRenderer->render($language->flag, $language->name) !!}
                @else
                    {{ $language->name }}
                @endif

                @if ($language->status)
                    <span
                        class="sr-only"
                        >{{ $language->status->label() }}</span
                    >
                @endif
            </span>
        @endforeach
    @endif
</div>
