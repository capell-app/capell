#!/usr/bin/env bash
# composer rector. A run over the whole repository keeps several PHP workers busy for minutes, and lanes running it
# outside heavy pushed the shared host's load past 30. So it runs either over the paths given or inside heavy, which
# admits it when the host has room:
#   composer rector -- packages/admin/src/Foo.php      (paths: runs now)
#   composer rector:changed                            (the files this branch changed)
#   heavy run -w 4 rector-all -- composer rector       (the whole repository)
# rector.php caps the workers at 4 (CAPELL_RECTOR_WORKERS changes it).
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
rector="${CAPELL_RECTOR_BIN:-$root/vendor/bin/rector}"

has_path=0
for arg in "$@"; do
    case "$arg" in
        -* | process) ;;
        *) has_path=1 ;;
    esac
done

# heavy exports HEAVY_SLOT_OWNER to the command it admitted, and only to that command.
if [[ $has_path -eq 0 && -z "${HEAVY_SLOT_OWNER:-}" ]]; then
    cat >&2 <<'MESSAGE'
composer rector: refusing a run over the whole repository outside heavy.
Give paths (composer rector -- <path>...), run composer rector:changed for this branch's files,
or run the whole repository through heavy: heavy run -w 4 rector-all -- composer rector
MESSAGE
    exit 2
fi

XDEBUG_MODE=off exec "${PHP_BINARY:-php}" "$rector" --no-progress-bar "$@"
