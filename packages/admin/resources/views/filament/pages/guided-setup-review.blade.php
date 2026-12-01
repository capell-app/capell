<dl class="space-y-2 text-sm">
    @foreach ($summary as $label => $value)
        <div class="flex flex-wrap gap-x-2">
            <dt class="font-semibold">{{ $label }}</dt>
            <dd>{{ $value }}</dd>
        </div>
    @endforeach
</dl>
