<div
    class="capell-themes__colors"
    aria-hidden="true"
>
    @foreach (array_unique($card->colors) as $color)
        <i style="background: {{ $color }}"></i>
    @endforeach
</div>
