{{-- Its own shadow root keeps the styles of the previewed theme out of the bar, and the bar's out of the theme. --}}
<div
    data-theme-preview-bar
    style="display: block; height: 0"
>
    {{-- A theme may animate the way from page to page. On the way back to the admin that can leave the tab without drawing. --}}
    <style>
        @@view-transition { navigation: none; }
    </style>
    <template shadowrootmode="open">
        <style>
            aside {
                align-items: center;
                background: #18181b;
                border-top: 1px solid rgb(255 255 255 / 0.2);
                bottom: 0;
                box-sizing: border-box;
                color: #fff;
                display: flex;
                flex-wrap: wrap;
                font: 400 15px/1.4 ui-sans-serif, system-ui, sans-serif;
                gap: 10px 20px;
                inset-inline: 0;
                justify-content: space-between;
                letter-spacing: normal;
                padding: 12px 20px;
                position: fixed;
                text-align: start;
                z-index: 2147483647;
            }

            p {
                color: #d4d4d8;
                margin: 0;
            }

            strong {
                color: #fff;
                font-weight: 600;
            }

            nav {
                display: flex;
                flex-wrap: wrap;
                gap: 8px;
            }

            a {
                align-items: center;
                border-radius: 8px;
                box-sizing: border-box;
                color: #fff;
                display: inline-flex;
                font-weight: 600;
                min-height: 44px;
                padding: 8px 14px;
                text-decoration: none;
            }

            a:hover {
                background: rgb(255 255 255 / 0.12);
            }

            a.use {
                background: #ffb900;
                color: #461901;
            }

            a.use:hover {
                background: #fcc800;
            }

            a:focus-visible {
                outline: 3px solid #fff;
                outline-offset: 2px;
            }
            @media
            print {
                           aside {
                               display: none;
                           }
                       }
        </style>
        <aside aria-label="{{ __('capell-admin::themes_screen.bar_label') }}">
            <p>
                <strong
                    >{{ __('capell-admin::themes_screen.bar_heading', ['theme' => $theme]) }}.</strong
                >
                @if ($inUse)
                    {{ __('capell-admin::themes_screen.bar_body_in_use', ['site' => $site]) }}
                @elseif ($current !== null)
                    {{ __('capell-admin::themes_screen.bar_body', ['site' => $site, 'current' => $current]) }}
                @else
                    {{ __('capell-admin::themes_screen.bar_body_no_theme', ['site' => $site]) }}
                @endif
            </p>
            <nav aria-label="{{ __('capell-admin::themes_screen.bar_label') }}">
                @if ($useUrl !== null)
                    <a
                        class="use"
                        href="{{ $useUrl }}"
                    >
                        {{ __('capell-admin::themes_screen.use') }}
                    </a>
                @endif

                <a
                    href="{{ $backUrl }}"
                    >{{ __('capell-admin::themes_screen.bar_back') }}</a
                >
            </nav>
        </aside>
    </template>
</div>
{{-- Room at the end of the page, so the bar never hides its last lines. --}}
<style>
    body {
        padding-block-end: 7rem !important;
    }
</style>
