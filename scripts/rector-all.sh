#!/usr/bin/env bash
# Whole-repository Rector: composer rector, rector:all and rector:all:check.
#
# A run over all of Core starts CAPELL_RECTOR_WORKERS workers (rector.php: the heavy slots held, else 2). Started by lanes outside the
# shared heavy queue, those runs pushed host load past 30 twice on the night of 2026-12-08. A run with paths, inside a heavy
# run (HEAVY_SLOT_OWNER) or in CI starts; any other whole-repository run is refused and names the command to use.
set -euo pipefail

paths=false
takes_value=false
for argument in "$@"; do
    if [[ "${takes_value}" == true ]]; then
        takes_value=false
        continue
    fi
    case "${argument}" in
        -c|--config|-a|--autoload-file|--output-format|--memory-limit|--only|--only-suffix) takes_value=true ;;
        -*) ;;
        *) paths=true ;;
    esac
done

if [[ "${paths}" == false && -z "${HEAVY_SLOT_OWNER:-}" && -z "${CI:-}" && -z "${GITHUB_ACTIONS:-}" ]]; then
    workers="${CAPELL_RECTOR_WORKERS:-4}"
    weight=$(( (workers * 3 + 3) / 4 ))
    script=rector
    changed=rector:changed
    for argument in "$@"; do
        if [[ "${argument}" == --dry-run ]]; then
            script=rector:all:check
            changed=rector:check
        fi
    done
    cat >&2 <<EOF
Refusing a whole-repository Rector run outside heavy: it starts ${workers} workers over all of Core.
Run it in the shared queue:  heavy run -w ${weight} core-rector -- composer ${script}
Or give it paths:            composer ${script} -- packages/core/src/Example.php
Or only your changes:        composer ${changed}
EOF
    exit 1
fi

exec env XDEBUG_MODE=off "${PHP_BINARY:-php}" vendor/bin/rector --no-progress-bar "$@"
