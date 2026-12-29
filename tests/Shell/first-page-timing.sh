#!/usr/bin/env bash
# Argument handling, budget enforcement and summary output of scripts/first-page-timing.sh.
# Real steps (composer, artisan) are replaced with fake ones, so this runs in seconds.
set -uo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
script="${FIRST_PAGE_TIMING_SCRIPT:-$root/scripts/first-page-timing.sh}"
scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
failures=0

check() { # description, expected, actual
    if [[ "$2" == "$3" ]]; then
        printf 'ok   %s\n' "$1"
    else
        printf 'FAIL %s (expected %s, got %s)\n' "$1" "$2" "$3"
        failures=$((failures + 1))
    fi
}

contains() { # description, file, needle
    if grep -qF -- "$3" "$2"; then
        printf 'ok   %s\n' "$1"
    else
        printf 'FAIL %s (missing "%s" in %s)\n' "$1" "$3" "$2"
        failures=$((failures + 1))
    fi
}

bash "$script" --help >"$scratch/help.out" 2>&1
check 'help exits 0' 0 $?
contains 'help prints usage' "$scratch/help.out" 'Usage:'

bash "$script" --nonsense >"$scratch/unknown.out" 2>&1
check 'unknown option exits 2' 2 $?
contains 'unknown option is named' "$scratch/unknown.out" '--nonsense'

bash "$script" --budget abc >"$scratch/budget.out" 2>&1
check 'non-numeric budget exits 2' 2 $?

bash "$script" --budget >"$scratch/novalue.out" 2>&1
check 'option without a value exits 2' 2 $?

bash "$script" --budget 0 >"$scratch/zero.out" 2>&1
check 'zero budget exits 2' 2 $?

bash "$script" --core-path "$scratch/missing" >"$scratch/core.out" 2>&1
check 'missing core path exits 2' 2 $?

fake_fast() { sleep 0; }
fake_slow() { sleep 2; }
fake_broken() { echo 'boom' >&2; return 7; }
fake_masked() {
    false
    echo 'a later command succeeded'
}

run_fake() { # budget, summary file, steps...
    local budget="$1" summary="$2"
    shift 2
    (
        # shellcheck source=/dev/null
        source "$script"
        parse_args --budget "$budget" --summary "$summary" --core-path "$root" --workdir "$scratch/work"
        STEPS=("$@")
        run_pipeline
    )
}

run_fake 30 "$scratch/ok.md" 'First step|fake_fast' 'Second step|fake_fast' >"$scratch/ok.out" 2>&1
check 'steps within budget exit 0' 0 $?
contains 'summary lists a step' "$scratch/ok.md" '| First step |'
contains 'summary has a total row' "$scratch/ok.md" '| **Total** |'

run_fake 1 "$scratch/slow.md" 'First step|fake_fast' 'Slow step|fake_slow' >"$scratch/slow.out" 2>&1
check 'slow step over budget exits 1' 1 $?
contains 'summary names the budget failure' "$scratch/slow.md" 'exceeded'
contains 'summary still lists the slow step' "$scratch/slow.md" '| Slow step |'

run_fake 30 "$scratch/broken.md" 'Broken step|fake_broken' 'Never reached|fake_fast' >"$scratch/broken.out" 2>&1
check 'failing step exits 1' 1 $?
contains 'failing step is marked' "$scratch/broken.md" 'failed'
contains 'later steps are marked skipped' "$scratch/broken.md" 'skipped'

run_fake 30 "$scratch/masked.md" 'Masked step|fake_masked' 'Never reached|fake_fast' >"$scratch/masked.out" 2>&1
check 'a step whose middle command fails exits 1 although its last command succeeded' 1 $?
contains 'the masked failure is marked' "$scratch/masked.md" '| Masked step | failed |'

(
    # shellcheck source=/dev/null
    source "$script"
    parse_args --core-path "$root"
    printf 'default=[%s]\n' "$(install_profile_args)"
    parse_args --core-path "$root" --minimal
    printf 'minimal=[%s]\n' "$(install_profile_args)"
) >"$scratch/profile.out" 2>&1
(
    # shellcheck source=/dev/null
    source "$script"
    parse_args --core-path "$root" --preset marketing --publish
    php() { echo '  --site-type[=SITE-TYPE]'; }
    printf 'preset=[%s]\n' "$(install_profile_args)"
) >>"$scratch/profile.out" 2>&1
contains 'default install passes no profile' "$scratch/profile.out" 'default=[]'
contains '--minimal passes Admin, Frontend and Foundation to capell:install' "$scratch/profile.out" 'minimal=[--packages=capell-app/admin,capell-app/frontend --theme=foundation]'
contains '--preset is passed to capell:install and --publish is not' "$scratch/profile.out" 'preset=[--site-type=marketing]'

(
    # shellcheck source=/dev/null
    source "$script"
    parse_args --core-path "$root"
    printf 'dev=[%s]\n' "$(create_project_stability_args)"
    parse_args --core-path "$root" --released-skeleton
    printf 'released=[%s]\n' "$(create_project_stability_args)"
) >"$scratch/stability.out" 2>&1
contains 'the skeleton development branch is the default' "$scratch/stability.out" 'dev=[--stability=dev]'
contains '--released-skeleton resolves the tagged release' "$scratch/stability.out" 'released=[]'

(
    # shellcheck source=/dev/null
    source "$script"
    parse_args --core-path "$root"
    LOG_DIR="$scratch/signin-logs"
    WORKDIR="$scratch/signin-work"
    APP_DIR="$scratch/not-an-app"
    mkdir -p "$LOG_DIR" "$WORKDIR" "$APP_DIR"
    printf 'nobody@example.test' >"$WORKDIR/admin.email"
    step_admin_sign_in
) >/dev/null 2>&1
signin_status=$?
check 'the sign-in step fails when the application cannot sign the administrator in' 1 $((signin_status > 0 ? 1 : 0))

# A bootstrap exception can leave php exiting 0; the step must still fail without the success line.
mkdir -p "$scratch/shim"
printf '#!/bin/sh\necho "Target class [request] does not exist."\nexit 0\n' >"$scratch/shim/php"
chmod +x "$scratch/shim/php"
(
    # shellcheck source=/dev/null
    source "$script"
    parse_args --core-path "$root"
    LOG_DIR="$scratch/shim-logs"
    WORKDIR="$scratch/shim-work"
    APP_DIR="$scratch/shim-app"
    mkdir -p "$LOG_DIR" "$WORKDIR" "$APP_DIR"
    printf 'admin@example.test' >"$WORKDIR/admin.email"
    PATH="$scratch/shim:$PATH"
    step_admin_sign_in
) >/dev/null 2>&1
shim_status=$?
check 'the sign-in step fails when php exits 0 without reporting the dashboard' 1 $((shim_status > 0 ? 1 : 0))

# The skeleton's development branch kept capell-app/installer after Core retired it, and the run
# failed on a long Composer resolution trace. The step must fail first and name the package.
mkdir -p "$scratch/retired-app"
echo '{"require": {"capell-app/core": "^1.0", "capell-app/installer": "^1.0"}}' >"$scratch/retired-app/composer.json"
(
    # shellcheck source=/dev/null
    source "$script"
    parse_args --core-path "$root"
    APP_DIR="$scratch/retired-app"
    skeleton_requires_nothing_retired
) >"$scratch/retired.out" 2>&1
check 'a skeleton that requires a package Core retired fails before Composer runs' 1 $?
contains 'the retired package is named' "$scratch/retired.out" 'still requires capell-app/installer which this Core retired'
echo '{"require": {"capell-app/core": "^1.0"}}' >"$scratch/retired-app/composer.json"
(
    # shellcheck source=/dev/null
    source "$script"
    parse_args --core-path "$root"
    APP_DIR="$scratch/retired-app"
    skeleton_requires_nothing_retired
) >/dev/null 2>&1
check 'a skeleton without retired packages passes the check' 0 $?

bash "$script" --memory-peak lots >"$scratch/peak.out" 2>&1
check 'a memory peak that is no number exits 2' 2 $?

peaks() { # lines of the recording
    printf '%b' "$1" >"$scratch/peaks.tsv"
    (
        # shellcheck source=/dev/null
        source "$script"
        check_memory_peaks "$scratch/peaks.tsv" 110
    ) >"$scratch/peaks.out" 2>&1
}
peaks '93\t128M\tcapell:install --no-interaction\n107\t128M\tcapell:install-step close:caches\n77\t1536M\tpackage:discover --ansi\n'
check 'an installation that stays below the peak passes' 0 $?
peaks '93\t128M\tcapell:install --no-interaction\n121\t128M\tcapell:install-step close:assets\n'
check 'an installation with one process above the peak fails' 1 $?
contains 'the process above the peak is named' "$scratch/peaks.out" 'capell:install-step close:assets needed 121 MB'
peaks '93\t4G\tcapell:install --no-interaction\n'
check 'an installation that had more memory than the default proves nothing' 1 $?
peaks ''
check 'an installation that recorded nothing proves nothing' 1 $?

recorder="$root/scripts/record-php-peak.php"
printf '<?php $held = str_repeat("x", 20 * 1048576);' >"$scratch/artisan"
CAPELL_MEMORY_PEAKS="$scratch/recorded.tsv" php -d memory_limit=128M -d "auto_prepend_file=$recorder" "$scratch/artisan" capell:install
check 'the recorder notes a command, its limit and a peak that covers what it held' 1 \
    "$(awk -F '\t' '$1 >= 20 && $2 == "128M" && $3 == "capell:install"' "$scratch/recorded.tsv" | wc -l | tr -d ' ')"

COMPOSER_DEV_MODE=1 CAPELL_MEMORY_PEAKS="$scratch/by-composer.tsv" php -d memory_limit=1536M -d "auto_prepend_file=$recorder" "$scratch/artisan" capell:package-cache
check 'the recorder leaves out what Composer starts with a limit of its own' 0 "$([[ -e "$scratch/by-composer.tsv" ]] && echo 1 || echo 0)"

bash "$script" --preset >"$scratch/nopreset.out" 2>&1
check '--preset without a value exits 2' 2 $?

(
    # shellcheck source=/dev/null
    source "$script"
    parse_args --core-path "$root"
    LOG_DIR="$scratch/logs"
    mkdir -p "$LOG_DIR"
    # shellcheck disable=SC2034 # read by step_admin_login in the sourced script
    PORT=1
    step_admin_login
) >/dev/null 2>&1
admin_status=$?
check 'the admin sign-in page step fails when nothing answers' 1 $((admin_status > 0 ? 1 : 0))

# The install step runs PHP that names Core classes. A class removed from Core (the install publish
# action went with the installer) otherwise fails only after capell:install has already succeeded.
missing=""
while IFS= read -r class; do
    path="${class//\\//}.php"
    path="${path#Capell/Core/}"
    [[ -f "$root/packages/core/src/$path" ]] || missing="$missing $class"
done < <(grep -o 'Capell\\Core\\[A-Za-z\\]*[A-Za-z]' "$script" | sort -u)
check 'every Core class the script names exists' '' "$missing"

if ((failures > 0)); then
    printf '%d check(s) failed\n' "$failures"
    exit 1
fi
printf 'all checks passed\n'
