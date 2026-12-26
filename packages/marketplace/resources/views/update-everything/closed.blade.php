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
    <title>
        {{ __('capell-marketplace::update_everything.closed_page_title') }}
    </title>
    <style>
        :root {
            color-scheme: light dark;
        }
        body {
            display: grid;
            min-height: 100vh;
            margin: 0;
            place-items: center;
            background: #fff;
            color: #18181b;
            font: 1rem/1.6 system-ui, sans-serif;
        }
        main {
            max-width: 32rem;
            padding: 1.5rem;
            text-align: center;
        }
        h1 {
            margin: 0 0 0.5rem;
            font-size: 1.5rem;
            line-height: 1.3;
        }
        p {
            margin: 0;
        }
        @media(prefers-color-scheme: dark)
        {
                       body {
                           background: #18181b;
                           color: #f4f4f5;
                       }
                   }
    </style>
</head>
<body>
    <main>
        <h1>
            {{ __('capell-marketplace::update_everything.closed_page_title') }}
        </h1>
        <p>{{ __('capell-marketplace::update_everything.closed_page_body') }}</p>
    </main>
</body>
</html>
