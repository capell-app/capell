@php
    use Capell\Core\Support\Content\PageHeading;
    use Capell\Frontend\Actions\GetPageVariablesAction;
@endphp

@props([
    'heading' => null,
    'headingSize' => 'h1',
    'title',
])
@php
    // Nested page context is not a text replacement for the translator.
    $variables = collect(GetPageVariablesAction::run())
        ->filter(static fn (mixed $value): bool => is_scalar($value) || $value instanceof Stringable)
        ->map(static fn (mixed $value): string => (string) $value)
        ->all();
@endphp
<{{ $headingSize }} class="capell-component capell-page-title">
    {{ PageHeading::show($heading, __($title, $variables), $variables) }}
</{{ $headingSize }}>
