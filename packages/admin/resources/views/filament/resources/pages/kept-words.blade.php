@props(['words' => []])

<div
    class="mb-3 flex flex-col gap-4"
    data-capell-kept-words
>
    @foreach ($words as $entry)
        <div class="flex flex-col gap-1">
            <div class="flex items-center justify-between gap-3">
                <span class="text-sm font-medium text-gray-950 dark:text-white">
                    {{ $entry['label'] }}
                </span>
                <button
                    type="button"
                    x-data="{ copied: false }"
                    data-text="{{ $entry['text'] }}"
                    x-on:click="copied = await {{ \Capell\Core\Support\Browser\ClipboardScript::copy('$el.dataset.text') }}; setTimeout(() => copied = false, 2000)"
                    aria-label="{{ __('capell-admin::scratch_drafts.kept_copy_field', ['field' => $entry['label']]) }}"
                    class="text-primary-600 dark:text-primary-400 min-h-11 px-2 text-sm font-medium hover:underline"
                >
                    <span x-show="! copied">
                        {{ __('capell-admin::scratch_drafts.kept_copy') }}
                    </span>
                    <span
                        x-cloak
                        x-show="copied"
                        role="status"
                    >
                        {{ __('capell-admin::scratch_drafts.kept_copied') }}
                    </span>
                </button>
            </div>
            <p
                class="max-h-60 overflow-y-auto rounded-lg bg-white p-3 text-sm break-words whitespace-pre-wrap text-gray-950 dark:bg-gray-900 dark:text-white"
                tabindex="0"
            >{{ $entry['text'] }}</p>
        </div>
    @endforeach
</div>
