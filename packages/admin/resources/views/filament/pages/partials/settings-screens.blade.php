@if ($groups !== [])
    <nav
        class="grid gap-6 sm:grid-cols-2 xl:grid-cols-3"
        aria-label="{{ __('capell-admin::settings_screens.list_label') }}"
        data-settings-screens
    >
        @foreach ($groups as $group)
            <section class="grid content-start gap-3">
                <h2
                    class="text-base font-semibold text-gray-950 dark:text-white"
                >
                    {{ $group->group->getLabel() }}
                </h2>
                <ul class="grid gap-3">
                    @foreach ($group->entries as $entry)
                        <li>
                            <a
                                href="{{ $entry->url }}"
                                class="flex flex-col gap-1"
                            >
                                <span
                                    class="text-sm font-medium text-primary-600 dark:text-primary-400"
                                    >{{ $entry->label }}</span
                                >
                                @if ($entry->description !== null)
                                    <span
                                        class="text-sm text-gray-600 dark:text-gray-400"
                                        >{{ $entry->description }}</span
                                    >
                                @endif
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </nav>
@endif
