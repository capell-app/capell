{{-- What changed in the default language, beside what this language says now. --}}
<div class="space-y-5">
    @foreach ($parts as $part)
        <section>
            <h3
                class="mb-2 text-sm font-semibold text-gray-950 dark:text-white"
            >
                {{ $part['label'] }}
            </h3>
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach ([[$sourceName, $sourceDirection, $part['source']], [$translationName, $translationDirection, $part['translation']]] as [$name, $direction, $text])
                    <div
                        class="min-w-0 rounded-lg border border-gray-200 p-3 dark:border-gray-700"
                    >
                        <p
                            class="mb-1 text-xs font-medium text-gray-500 dark:text-gray-400"
                        >
                            {{ $name }}
                        </p>
                        @if ($text !== '')
                            <p
                                dir="{{ $direction }}"
                                class="text-sm break-words whitespace-pre-line text-gray-950 dark:text-white"
                            >
                                {{ $text }}
                            </p>
                        @else
                            <p class="text-sm text-gray-500 dark:text-gray-400">
                                {{ __('capell-admin::translation_review.no_text') }}
                            </p>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endforeach
</div>
