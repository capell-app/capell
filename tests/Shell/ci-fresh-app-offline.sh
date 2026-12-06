#!/usr/bin/env bash
# The scripts that build a fresh app in CI (upgrade path, first-page timing) must not depend on
# a font CDN or on opcache in PHP's dev server: a slow fonts.bunny.net failed the merge queue with
# ETIMEDOUT, and the dev server segfaulted in opcache.so. Both are unrelated to the change under
# test. Runs in seconds; no app is built.
# shellcheck disable=SC2030,SC2031 # each case sources a script in its own subshell on purpose
set -uo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
scripts=("${UPGRADE_PATH_SCRIPT:-$root/scripts/upgrade-path.sh}" "${FIRST_PAGE_TIMING_SCRIPT:-$root/scripts/first-page-timing.sh}")
workflows=("$root/.github/workflows/upgrade-path.yml" "$root/.github/workflows/first-page-timing.yml")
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

# Stands in for a font CDN that does not answer: any request to a font host throws.
cat >"$scratch/fonts-network-down.mjs" <<'NETWORK'
const realFetch = globalThis.fetch
globalThis.fetch = async (input, init) => {
    const host = new URL(typeof input === 'string' ? input : input.url).hostname
    if (host.startsWith('fonts.')) {
        throw new Error(`network fetch of ${host}`)
    }
    return realFetch(input, init)
}
NETWORK
# The request laravel-vite-plugin makes for bunny('Instrument Sans'), then one of its font files.
cat >"$scratch/fonts-request.mjs" <<'REQUEST'
const css = await (await fetch('https://fonts.bunny.net/css2?family=Instrument+Sans:ital,wght@0,400;0,600;1,400&display=swap&subset=latin')).text()
const faces = [...css.matchAll(/font-style: (\w+);\s+font-weight: (\d+);[\s\S]*?url\((\S+?)\)/g)]
console.log(faces.map(([, style, weight]) => `${style} ${weight}`).join(', '))
const file = await fetch(faces[0][3])
console.log(`font file ${file.status} ${(await file.arrayBuffer()).byteLength > 0 ? 'with bytes' : 'empty'}`)
REQUEST

for script in "${scripts[@]}"; do
    name="$(basename "$script" .sh)"
    (
        # shellcheck source=/dev/null
        source "$script"
        export NODE_OPTIONS="--import \"$scratch/fonts-network-down.mjs\""
        use_offline_fonts
        node "$scratch/fonts-request.mjs"
    ) >"$scratch/$name-fonts.out" 2>&1
    check "$name: a font request is answered while the font hosts are unreachable" 0 $?
    contains "$name: every requested weight and style gets a face" "$scratch/$name-fonts.out" 'normal 400, normal 600, italic 400'
    contains "$name: the face points at a font file that is answered too" "$scratch/$name-fonts.out" 'font file 200 with bytes'

    # main() turns the font hosts off before run_pipeline starts any build.
    order="$(awk '/^main\(\) \{/ { inside = 1 } inside && /^    use_offline_fonts$/ { print "fonts" } inside && /^    run_pipeline$/ { print "pipeline" } inside && /^\}/ { exit }' "$script" | tr '\n' ' ')"
    check "$name: main turns the font hosts off before the pipeline runs" 'fonts pipeline ' "$order"
done

# `php artisan serve` runs PHP's cli-server SAPI, which follows opcache.enable, not
# opcache.enable_cli; with only enable_cli off, the dev server crashed in opcache.so.
for workflow in "${workflows[@]}"; do
    grep -qE '^ +ini-values: .*opcache\.enable=0' "$workflow"
    check "$(basename "$workflow"): opcache is off for the dev server" 0 $?
done

if ((failures > 0)); then
    printf '%d check(s) failed\n' "$failures"
    exit 1
fi
printf 'all checks passed\n'
