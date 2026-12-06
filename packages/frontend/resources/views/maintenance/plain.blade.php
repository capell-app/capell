{{-- Served as a static file while the site is in maintenance mode, so it carries its own styles. --}}
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8" />
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    />
    <meta
        name="robots"
        content="noindex"
    />
    <title>{{ $title }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; background: #f8fafc; color: #0f172a; font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
        main { display: grid; min-height: 100vh; place-items: center; padding: 2rem; }
        .maintenance { display: grid; gap: 1.25rem; justify-items: center; max-width: 32rem; text-align: center; }
        .maintenance__logo { width: min(13rem, 60vw); height: auto; }
        h1 { margin: 0; font-size: clamp(1.75rem, 4vw, 2.25rem); line-height: 1.2; }
        .maintenance__message { color: #475569; font-size: 1.0625rem; line-height: 1.6; }
        .maintenance__message > :first-child { margin-top: 0; }
        .maintenance__message > :last-child { margin-bottom: 0; }
    </style>
</head>
<body>
    <main>
        <div class="maintenance">
            @if ($logoUrl !== null)
                <img
                    class="maintenance__logo"
                    src="{{ $logoUrl }}"
                    alt="{{ $siteName }}"
                />
            @endif
            <h1>{{ $title }}</h1>
            @if ($message !== '')
                <div class="maintenance__message">{!! $message !!}</div>
            @endif
        </div>
    </main>
</body>
</html>
