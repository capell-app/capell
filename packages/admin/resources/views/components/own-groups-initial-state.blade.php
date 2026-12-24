{{--
    Filament keeps a list of closed menu groups in the browser and writes it once, so a group added later is
    not on it and starts open. This closes a group of the site's own the first time a browser meets it, and
    opens the one that holds the open screen. It runs after Filament's own script and before Alpine reads the list.
--}}
<script
    @if (filled($cspNonce = \Illuminate\Support\Facades\Vite::cspNonce())) nonce="{{ $cspNonce }}" @endif
>
    (() => {
        const closedKey = 'filament:sidebar:collapsed_groups';
        const seenKey = 'capell:sidebar:seen_groups';
        const groups = [
            ...document.currentScript
                .closest('nav')
                .querySelectorAll('[data-capell-own-group]'),
        ];

        if (groups.length === 0) {
            return;
        }

        try {
            const read = (key) => new Set(JSON.parse(localStorage.getItem(key)) ?? []);
            const closed = read(closedKey);
            const seen = read(seenKey);

            groups.forEach((group) => {
                const label = group.dataset.groupLabel;

                if (group.classList.contains('fi-active')) {
                    closed.delete(label);
                } else if (! seen.has(label)) {
                    closed.add(label);
                }

                seen.add(label);
            });

            localStorage.setItem(seenKey, JSON.stringify([...seen]));

            const sidebar = window.Alpine?.store('sidebar');

            if (sidebar) {
                sidebar.collapsedGroups = [...closed];

                return;
            }

            localStorage.setItem(closedKey, JSON.stringify([...closed]));

            groups.forEach((group) => {
                const isClosed = closed.has(group.dataset.groupLabel);

                group.classList.toggle('fi-collapsed', isClosed);
                group.querySelector('.fi-sidebar-group-items').style.display = isClosed ? 'none' : '';
            });
        } catch {
            // Without browser storage the groups stay as Filament shows them.
        }
    })();
</script>
