@php
    use Capell\Admin\Actions\Themes\DressThemePreviewAction;

    $component = $livewire ?? (isset($getLivewire) ? $getLivewire() : null);
    $screen = $component->getThemesScreen();
    $current = $screen->current;
    $colorStyle = static fn ($card): string => sprintf(
        '--theme-button: %s; --theme-page: %s; --theme-words: %s',
        $card->colors[0],
        $card->colors[1],
        $card->colors[2],
    );
@endphp

@once
    <style>
        .capell-themes {
            --themes-ring: rgb(24 24 27 / 0.16);
            --themes-soft: rgb(82 82 91);
            container-type: inline-size;
            display: grid;
            gap: 1.75rem;
        }

        .dark .capell-themes {
            --themes-ring: rgb(255 255 255 / 0.2);
            --themes-soft: rgb(212 212 216);
        }

        .capell-themes h2,
        .capell-themes h3 {
            color: rgb(9 9 11);
            letter-spacing: -0.01em;
        }

        .dark .capell-themes h2,
        .dark .capell-themes h3 {
            color: #fff;
        }

        .capell-themes p {
            color: var(--themes-soft);
        }

        .capell-themes__card {
            background: #fff;
            border-radius: 0.875rem;
            box-shadow:
                0 0 0 1px var(--themes-ring),
                0 1px 2px rgb(0 0 0 / 0.05);
        }

        .dark .capell-themes__card {
            background: rgb(24 24 27);
        }

        .capell-themes__site {
            align-items: center;
            display: flex;
            flex-wrap: wrap;
            font-weight: 600;
            gap: 0.5rem 0.75rem;
            margin-bottom: 0.75rem;
        }

        .capell-themes__site > div {
            max-width: 100%;
            min-width: 14rem;
        }

        .capell-themes__current {
            align-items: center;
            display: grid;
            gap: 1.75rem;
            grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
            padding: 1.125rem;
        }

        .capell-themes__current h2 {
            font-size: 1.5rem;
            font-weight: 700;
            line-height: 1.25;
            margin: 0.5rem 0 0.375rem;
        }

        .capell-themes__current p {
            max-width: 44ch;
        }

        .capell-themes__live {
            align-items: center;
            background: rgb(220 252 231);
            border-radius: 0.4375rem;
            color: rgb(1 102 48);
            display: inline-flex;
            font-size: 0.8125rem;
            font-weight: 600;
            gap: 0.4375rem;
            padding: 0.1875rem 0.625rem;
        }

        .dark .capell-themes__live {
            background: rgb(3 46 21);
            color: rgb(185 248 207);
        }

        .capell-themes__live svg {
            flex: none;
            height: 1rem;
            width: 1rem;
        }

        .capell-themes__picture {
            aspect-ratio: 16 / 10;
            background: var(--theme-page);
            border-radius: 0.5625rem;
            box-shadow: 0 0 0 1px var(--themes-ring);
            overflow: hidden;
            position: relative;
        }

        .capell-themes__picture img,
        .capell-themes__drawing {
            height: 100%;
            inset: 0;
            position: absolute;
            width: 100%;
        }

        .capell-themes__picture img {
            object-fit: cover;
            object-position: top;
        }

        .capell-themes__drawing {
            align-content: center;
            display: grid;
            gap: 5%;
            padding: 8%;
        }

        .capell-themes__drawing i {
            background: var(--theme-words);
            border-radius: 2px;
            display: block;
            height: 0.375rem;
            opacity: 0.35;
            width: 62%;
        }

        .capell-themes__drawing i:first-child {
            height: 0.875rem;
            opacity: 1;
            width: 48%;
        }

        .capell-themes__drawing i:last-child {
            background: var(--theme-button);
            height: 1.25rem;
            opacity: 1;
            width: 26%;
        }

        .capell-themes__home {
            border: 0;
            height: 800px;
            inset-block-start: 0;
            left: 0;
            opacity: 0;
            pointer-events: none;
            position: absolute;
            transform-origin: 0 0;
            transition: opacity 0.2s;
            width: 1280px;
        }

        .capell-themes__home--ready {
            opacity: 1;
        }

        .capell-themes__colors {
            display: flex;
            gap: 0.375rem;
            margin: 0.875rem 0 1.125rem;
        }

        .capell-themes__colors i {
            border-radius: 50%;
            box-shadow: inset 0 0 0 1px rgb(127 127 127 / 0.6);
            height: 1.375rem;
            width: 1.375rem;
        }

        .capell-themes__others-heading {
            font-size: 1.125rem;
            font-weight: 600;
            margin-bottom: 0.75rem;
        }

        .capell-themes__others {
            display: grid;
            gap: 1rem;
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }

        .capell-themes__other {
            align-items: start;
            display: grid;
            gap: 1rem;
            grid-template-columns: 12.5rem minmax(0, 1fr);
            padding: 0.75rem;
        }

        .capell-themes__other .capell-themes__picture {
            aspect-ratio: 16 / 11;
            border-radius: 0.5rem;
        }

        .capell-themes__other h3 {
            font-size: 1rem;
            font-weight: 600;
            overflow-wrap: anywhere;
        }

        .capell-themes__other p {
            -webkit-box-orient: vertical;
            -webkit-line-clamp: 3;
            display: -webkit-box;
            font-size: 0.875rem;
            line-height: 1.25rem;
            overflow: hidden;
        }

        .capell-themes__other p.capell-themes__elsewhere {
            font-weight: 600;
            margin-top: 0.25rem;
        }

        .capell-themes__other .capell-themes__colors {
            margin: 0.5rem 0 0.625rem;
        }

        .capell-themes__other .capell-themes__colors i {
            height: 1rem;
            width: 1rem;
        }

        .capell-themes__buttons {
            align-items: center;
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem 0.875rem;
        }

        .capell-themes__buttons .fi-btn,
        .capell-themes__buttons .fi-link {
            min-height: 2.75rem;
        }

        .capell-themes__buttons .fi-link-label {
            align-self: center;
        }

        .capell-themes__note {
            margin-top: 1rem;
            padding: 1.125rem;
        }

        .capell-themes__note h3 {
            font-weight: 600;
        }

        .capell-themes__empty {
            padding: 1.5rem;
        }
        @container(max-width: 60rem)
        {
                   .capell-themes__others {
                       grid-template-columns: minmax(0, 1fr);
                   }
               }
        @container(max-width: 40rem)
        {
                   .capell-themes__current {
                       gap: 1rem;
                       grid-template-columns: minmax(0, 1fr);
                       padding: 0.75rem;
                   }

                   .capell-themes__other {
                       grid-template-columns: 6.875rem minmax(0, 1fr);
                   }

                   .capell-themes__other .capell-themes__picture {
                       aspect-ratio: 1;
                   }
               }
        @media(prefers-reduced-motion: reduce)
        {
                   .capell-themes__home {
                       transition: none;
                   }
               }
    </style>
@endonce

{{-- Drawn here, once for the page: the table would otherwise draw them inside the closed developer section, out of sight. --}}
<x-filament-actions::modals />

<div class="capell-themes">
    <section aria-label="{{ __('capell-admin::themes_screen.your_theme') }}">
        @if (count($screen->sites) > 1)
            <div class="capell-themes__site">
                <label
                    for="capell-themes-site"
                    >{{ __('capell-admin::themes_screen.site') }}</label
                >
                <x-filament::input.wrapper>
                    <x-filament::input.select
                        id="capell-themes-site"
                        wire:model.live="shownSiteId"
                    >
                        @foreach ($screen->sites as $siteId => $siteName)
                            <option
                                value="{{ $siteId }}"
                                @selected($siteId === $screen->siteId)
                            >
                                {{ $siteName }}
                            </option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </div>
        @endif

        @if ($current !== null)
            <div
                class="capell-themes__card capell-themes__current"
                style="{{ $colorStyle($current) }}"
            >
                {{-- The site's own home page in a frame of its own, asked for once this screen is there and idle.
                    Until it arrives, or when it cannot, the theme's picture stays in its place. --}}
                <div
                    class="capell-themes__picture"
                    role="img"
                    aria-label="{{ $screen->homePictureUrl === null ? __('capell-admin::themes_screen.theme_picture', ['theme' => $current->title]) : __('capell-admin::themes_screen.home_picture', ['theme' => $current->title]) }}"
                    wire:ignore
                    wire:key="home-picture-{{ $screen->siteId }}-{{ $current->themeId }}-{{ hash('xxh32', implode(',', $current->colors)) }}"
                    data-home-picture
                    @if ($screen->homePictureUrl !== null)
                        x-data="{
                            address: null,
                            ready: false,
                            scale: 0.5,
                            init() {
                                const size = new ResizeObserver(() => (this.scale = this.$el.clientWidth / 1280))
                                size.observe(this.$el)
                                const ask = () =>
                                    (window.requestIdleCallback ?? ((then) => setTimeout(then, 300)))(
                                        () => (this.address = @js($screen->homePictureUrl)),
                                    )
                                document.readyState === 'complete' ? ask() : window.addEventListener('load', ask, { once: true })
                            },
                            arrived(frame) {
                                try {
                                    this.ready = frame.contentDocument.querySelector('meta[name={{ DressThemePreviewAction::MARK }}]') !== null
                                } catch {
                                    this.ready = false
                                }
                                if (! this.ready) this.address = null
                            },
                        }"
                    @endif
                >
                    @include('capell-admin::filament.resources.themes.theme-picture', ['card' => $current])

                    @if ($screen->homePictureUrl !== null)
                        <template x-if="address">
                            <iframe
                                class="capell-themes__home"
                                x-bind:class="{ 'capell-themes__home--ready': ready }"
                                x-bind:src="address"
                                x-bind:style="{ transform: `scale(${scale})` }"
                                x-on:load="arrived($el)"
                                sandbox="allow-same-origin"
                                scrolling="no"
                                tabindex="-1"
                                aria-hidden="true"
                                inert
                            ></iframe>
                        </template>
                    @endif
                </div>

                <div>
                    <span class="capell-themes__live">
                        <x-filament::icon icon="heroicon-o-globe-alt" />
                        {{ __('capell-admin::themes_screen.in_use') }}
                    </span>
                    <h2>{{ $current->title }}</h2>
                    <p>{{ $current->summary() }}</p>
                    @include('capell-admin::filament.resources.themes.theme-colors', ['card' => $current])
                    <x-filament::button
                        size="lg"
                        wire:click="mountTableAction('edit', '{{ $current->themeId }}')"
                    >
                        {{ __('capell-admin::themes_screen.change_look') }}
                    </x-filament::button>
                </div>
            </div>

            @foreach ($screen->notes as $note)
                <div class="capell-themes__card capell-themes__note">
                    <h3>{{ $note->title }}</h3>
                    @foreach ($note->lines as $line)
                        <p>{{ $line }}</p>
                    @endforeach
                </div>
            @endforeach
        @else
            <div class="capell-themes__card capell-themes__empty">
                <h2>
                    {{ $screen->siteId === null ? __('capell-admin::themes_screen.no_site_heading') : __('capell-admin::themes_screen.no_theme_heading') }}
                </h2>
                <p>{{ $screen->siteId === null ? __('capell-admin::themes_screen.no_site_body') : __('capell-admin::themes_screen.no_theme_body') }}</p>
            </div>
        @endif
    </section>

    <section aria-labelledby="capell-themes-others">
        <h2
            id="capell-themes-others"
            class="capell-themes__others-heading"
        >
            {{ __('capell-admin::themes_screen.others') }}
        </h2>

        @if ($screen->others === [])
            <p>{{ __('capell-admin::themes_screen.no_others') }}</p>
        @else
            <div class="capell-themes__others">
                @foreach ($screen->others as $card)
                    @php($chosen = $card->themeId ?? $card->themeKey)
                    <article
                        class="capell-themes__card capell-themes__other"
                        style="{{ $colorStyle($card) }}"
                        wire:key="theme-{{ $chosen }}"
                    >
                        <div class="capell-themes__picture">
                            @include('capell-admin::filament.resources.themes.theme-picture', ['card' => $card])
                        </div>
                        <div>
                            <h3>{{ $card->title }}</h3>
                            <p>{{ $card->summary() }}</p>
                            @if ($card->active)
                                <p class="capell-themes__elsewhere">{{ __('capell-admin::themes_screen.in_use_elsewhere') }}</p>
                            @endif

                            @include('capell-admin::filament.resources.themes.theme-colors', ['card' => $card])
                            <div class="capell-themes__buttons">
                                @if ($screen->canSwitch)
                                    <x-filament::button
                                        color="gray"
                                        aria-label="{{ __('capell-admin::themes_screen.use_label', ['theme' => $card->title]) }}"
                                        wire:click="mountAction('useTheme', {{ Js::from(['theme' => $chosen, 'site' => $screen->siteId]) }})"
                                    >
                                        {{ __('capell-admin::themes_screen.use') }}
                                    </x-filament::button>
                                @endif

                                @if ($screen->siteId !== null)
                                    <x-filament::link
                                        tag="button"
                                        aria-label="{{ __('capell-admin::themes_screen.preview_label', ['theme' => $card->title]) }}"
                                        wire:click="previewTheme({{ Js::from($chosen) }})"
                                    >
                                        {{ __('capell-admin::themes_screen.preview') }}
                                    </x-filament::link>
                                @endif
                            </div>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </section>
</div>
