@php
    use Capell\Admin\Support\Pages\NarrowScreen;
@endphp

<script
    @if (filled($cspNonce = \Illuminate\Support\Facades\Vite::cspNonce())) nonce="{{ $cspNonce }}" @endif
>
    (() => {
        const narrow = window.matchMedia('(max-width: {{ NarrowScreen::WIDE_FROM - 1 }}px)');
        const remember = () => {
            document.cookie = '{{ NarrowScreen::COOKIE }}=' + (narrow.matches ? '1' : '0')
                + '; Path=/; Max-Age=31536000; SameSite=Lax' + (window.location.protocol === 'https:' ? '; Secure' : '');
        };

        remember();
        narrow.addEventListener('change', remember);
    })();
</script>
