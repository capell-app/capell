@php
    /*
     * A film that plays from its provider. The frame holds only a play mark of
     * our own; the provider is asked for the film once a visitor presses it.
     */
    $playUrl = $embedUrl . (str_contains($embedUrl, '?') ? '&' : '?') . 'autoplay=1';
    $playMark =
        '<style>html,body{height:100%;margin:0;background:#111827}a{display:flex;height:100%;align-items:center;justify-content:center}a:focus-visible{outline:3px solid #fff;outline-offset:-6px}svg{width:80px;height:80px}</style>' .
        '<a href="' .
        e($playUrl) .
        '" aria-label="' .
        e($title) .
        '"><svg viewBox="0 0 80 80" aria-hidden="true"><circle cx="40" cy="40" r="40" fill="#fff"/><path d="M32 24v32l26-16z" fill="#111827"/></svg></a>';
@endphp

<iframe
    srcdoc="{{ $playMark }}"
    title="{{ $title }}"
    @if ($width)
        width="{{ $width }}"
    @endif
    class="max-w-full {{ $class }}"
    style="border: 0; height: auto; aspect-ratio: 16 / 9"
    allow="autoplay; encrypted-media; picture-in-picture; fullscreen"
    allowfullscreen
    referrerpolicy="strict-origin-when-cross-origin"
></iframe>
