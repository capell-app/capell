<div
    class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4"
    aria-busy="true"
>
    @for ($i = 0; $i < $count; $i++)
        <div class="h-24 rounded-lg bg-gray-100 dark:bg-white/5"></div>
    @endfor
</div>
