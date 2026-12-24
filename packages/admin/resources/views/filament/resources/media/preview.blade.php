@props(['previewUrl' => null, 'name' => '', 'notice' => null, 'details' => []])

<div class="flex flex-col gap-4">
    @if ($previewUrl)
        <img
            src="{{ $previewUrl }}"
            alt="{{ $name }}"
            class="w-full rounded-lg object-contain"
        />
    @endif

    @if ($notice)
        <p class="text-sm text-gray-950 dark:text-white">{{ $notice }}</p>
    @endif

    <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
        @foreach ($details as $label => $value)
            <dt class="text-gray-500 dark:text-gray-400">{{ $label }}</dt>
            <dd class="text-gray-950 dark:text-white">{{ $value }}</dd>
        @endforeach
    </dl>
</div>
