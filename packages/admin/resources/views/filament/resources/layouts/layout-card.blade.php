@php
    use Capell\Admin\Support\Layouts\LayoutCardData;

    $layout = $getRecord();
    $card = LayoutCardData::fromLayout($layout);
@endphp

@once
    <style>
        .capell-layout-card-record {
            padding: 0;
            position: relative;
        }

        .capell-layout-card-record.fi-ta-record-with-content-prefix {
            grid-template-columns: minmax(0, 1fr);
        }

        .capell-layout-card-record > .fi-ta-record-checkbox {
            position: absolute;
            inset-inline-start: 1rem;
            margin: 0;
            top: 1.25rem;
            z-index: 20;
        }

        .capell-layout-card-record > .fi-ta-record-content-ctn {
            min-width: 0;
            padding: 0;
        }

        .fi-ta-content-ctn .fi-ta-content .capell-layout-card-record > .fi-ta-record-content-ctn .fi-ta-record-content {
            padding: 0;
        }

        /* Room for the tick box on one side and the buttons on the other. */
        .capell-layout-card-head {
            padding-block: 1rem 0.75rem;
            padding-inline: 2.75rem 6rem;
        }

        .capell-layout-card-record .fi-ta-actions {
            align-items: center;
            gap: 0.25rem;
            inset-inline-end: 0.75rem;
            margin: 0;
            padding: 0.25rem;
            position: absolute;
            top: 0.625rem;
            z-index: 10;
        }

        .capell-layout-card-record .fi-ta-actions.fi-align-start {
            justify-content: flex-end;
        }
    </style>
@endonce

<div
    class="overflow-hidden rounded-lg"
    data-capell-layout-card="{{ $card->key }}"
>
    <div class="capell-layout-card-head min-w-0">
        <h3
            class="truncate text-base font-semibold text-gray-950 dark:text-white"
        >
            {{ $card->title }}
        </h3>
        <p class="mt-0.5 truncate text-xs text-gray-500 dark:text-gray-400">
            {{ $card->key }}
        </p>
    </div>

    @if ($card->imageUrl !== null)
        <img
            src="{{ $card->imageUrl }}"
            alt=""
            class="aspect-[16/10] w-full bg-gray-100 object-cover dark:bg-gray-950"
            loading="lazy"
        />
    @endif

    <div @class(['space-y-4 px-4 pb-4', 'pt-4' => $card->imageUrl !== null])>
        <div
            class="min-h-8 space-y-1 text-sm leading-6 text-gray-600 dark:text-gray-300"
        >
            @include('capell-admin::components.record-state-summary', [
                'states' => $card->states(),
                'relationships' => $card->relationships(),
            ])

            @if ($card->themeName !== null)
                <p class="truncate">{{ $card->themeName }}</p>
            @endif

            @if ($card->siteName !== null)
                <p class="truncate">{{ $card->siteName }}</p>
            @endif
        </div>

        <details
            class="group/details border-t border-gray-100 pt-3 dark:border-white/10"
        >
            <summary
                class="flex cursor-pointer list-none items-center justify-between gap-3 text-sm font-medium text-gray-700 marker:hidden dark:text-gray-200"
            >
                <span class="flex items-center gap-2">
                    <span
                        class="bg-primary-50 text-primary-600 dark:bg-primary-400/10 dark:text-primary-300 grid size-5 place-items-center rounded-md text-xs font-semibold"
                    >
                        {{ $card->containerCount }}
                    </span>
                    <span>
                        {{ __('capell-admin::table.layout_containers') }}
                    </span>
                </span>
                <span
                    class="text-xs font-medium text-gray-500 dark:text-gray-400"
                >
                    {{ __('capell-admin::table.expand') }}
                </span>
            </summary>

            <div class="mt-3 grid gap-2 text-sm sm:grid-cols-2">
                @forelse ($card->containerNames as $containerName)
                    <div
                        class="flex items-center gap-2 rounded-md bg-gray-50 px-3 py-2 text-gray-700 dark:bg-white/5 dark:text-gray-200"
                    >
                        <span
                            class="bg-primary-500 size-1.5 shrink-0 rounded-full"
                        ></span>
                        <span class="truncate">{{ $containerName }}</span>
                    </div>
                @empty
                    <p class="text-sm text-gray-500 sm:col-span-2 dark:text-gray-400">
                        {{ __('capell-admin::table.layout_no_containers') }}
                    </p>
                @endforelse
            </div>
        </details>

        <div
            class="flex items-center justify-between border-t border-gray-100 pt-3 text-xs dark:border-white/10"
        >
            <span class="font-medium text-gray-500 dark:text-gray-400">
                {{ __('capell-admin::table.last_updated') }} {{ $card->lastUpdated }}
            </span>

            @if ($card->isDefault)
                <span
                    class="bg-primary-50 text-primary-700 dark:bg-primary-400/10 dark:text-primary-300 rounded-md px-2 py-1 font-medium"
                >
                    {{ __('capell-admin::table.default') }}
                </span>
            @endif
        </div>
    </div>
</div>
