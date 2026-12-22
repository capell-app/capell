@php
    /** @var \Capell\Admin\Support\Users\PersonSiteRoles $roles */
    $changeRole = $getAction(\Capell\Admin\Filament\Resources\Users\Actions\SiteRoleActions::CHANGE_ON_ONE);
    $removeAccess = $getAction(\Capell\Admin\Filament\Resources\Users\Actions\SiteRoleActions::REMOVE_FROM_ONE);
@endphp

<div class="space-y-4 text-sm">
    <p class="font-medium text-gray-950 dark:text-white">
        {{ $roles->summary() }}
    </p>

    @if ($roles->rolesCountEverywhereNotice() !== null)
        <x-filament::callout
            color="warning"
            icon="heroicon-o-exclamation-triangle"
            :description="$roles->rolesCountEverywhereNotice()"
        />
    @endif

    @if ($roles->sites !== [])
        <ul class="divide-y divide-gray-200 dark:divide-white/10">
            @foreach ($roles->sites as $site)
                <li
                    class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3"
                    wire:key="site-role-{{ $site->siteId }}"
                >
                    <div class="min-w-0">
                        <p class="font-medium text-gray-950 dark:text-white">
                            {{ $site->siteName }}
                        </p>
                        <p class="text-gray-600 dark:text-gray-400">
                            {{ $site->rolesInWords() }}
                        </p>
                    </div>

                    @if ($changeRole?->isVisible())
                        <div class="flex items-center gap-4">
                            {{ $changeRole(['site' => $site->siteId]) }} {{ $removeAccess(['site' => $site->siteId]) }}
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</div>
