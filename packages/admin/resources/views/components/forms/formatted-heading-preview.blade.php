@props(['heading'])
{{-- The heading as visitors get it, cleaned. The theme's own colours show on the page itself. --}}
<div class="capell-heading-preview">
    <style>
        .capell-heading-preview__words {
            font-size: 1.75rem;
            font-weight: 600;
            line-height: 1.2;
            overflow-wrap: anywhere;
            text-wrap: balance;
        }
        .capell-heading-preview__words .accent {
            color: var(--primary-600);
        }
        .dark .capell-heading-preview__words .accent {
            color: var(--primary-400);
        }
        .capell-heading-preview__words .muted {
            color: color-mix(in srgb, currentcolor 72%, transparent);
        }
    </style>
    <p class="text-sm text-gray-600 dark:text-gray-400">{{ __('capell-admin::form.heading_preview') }}</p>
    <div
        aria-live="polite"
        class="capell-heading-preview__words mt-1 text-gray-950 dark:text-white"
    >
        {{ $heading }}
    </div>
</div>
