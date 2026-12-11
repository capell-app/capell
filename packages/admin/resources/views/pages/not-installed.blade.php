<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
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
    <title>{{ __('capell-admin::message.not_installed_heading') }}</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 0; min-height: 100vh; display: grid; place-items: center; background: #f8fafc; color: #0f172a; }
        main { max-width: 32rem; padding: 2rem; }
        h1 { font-size: 1.25rem; margin: 0 0 .75rem; }
        p { line-height: 1.5; margin: 0 0 1rem; }
        code { display: block; padding: .75rem 1rem; border-radius: .375rem; background: #0f172a; color: #f8fafc; font-size: .95rem; }
    </style>
</head>
<body>
    <main>
        <h1>{{ __('capell-admin::message.not_installed_heading') }}</h1>
        <p>{{ __('capell-admin::message.not_installed_body') }}</p>
        <code>{{ $command }}</code>
    </main>
</body>
</html>
