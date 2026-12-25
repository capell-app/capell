<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8" />
    <meta
        name="viewport"
        content="width=device-width, initial-scale=1"
    />
    <title>
        {{ __('capell-admin::themes_screen.cannot_show_heading', ['theme' => $theme]) }}
    </title>
    <style>
        :root {
            color-scheme: light dark;
        }

        body {
            display: grid;
            font: 400 1rem/1.5 ui-sans-serif, system-ui, sans-serif;
            margin: 0;
            min-height: 100vh;
            padding: 1.5rem;
            place-content: center;
        }

        main {
            max-width: 34rem;
        }

        h1 {
            font-size: 1.5rem;
            line-height: 1.25;
        }

        a {
            color: inherit;
            display: inline-block;
            font-weight: 600;
            padding: 0.625rem 0;
        }
    </style>
</head>
<body>
    <main>
        <h1>
            {{ __('capell-admin::themes_screen.cannot_show_heading', ['theme' => $theme]) }}
        </h1>
        <p>{{ __('capell-admin::themes_screen.cannot_show_body', ['theme' => $theme, 'layout' => $layout]) }}</p>
        <a
            href="{{ $backUrl }}"
            >{{ __('capell-admin::themes_screen.bar_back') }}</a
        >
    </main>
</body>
</html>
