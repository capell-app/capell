#!/usr/bin/env bash
# A turbo push still runs the secrets scan before the push, defers the slow
# analysis until the remote advertises the pushed commit, and reports once.
# The real pre-push snapshot hook runs; a stub pre-commit records which hooks
# it was allowed to run, and a stub gh records the report.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
export HOME="$scratch/home" XDG_CONFIG_HOME="$scratch/config"
unset TURBO SKIP
export GIT_AUTHOR_NAME=Test GIT_AUTHOR_EMAIL=test@example.test
export GIT_COMMITTER_NAME=Test GIT_COMMITTER_EMAIL=test@example.test
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
export CAPELL_TEST_TURBO_PUSH_WAIT_SECONDS=20
mkdir -p "$HOME" "$scratch/bin" "$scratch/hooks"
export EVENTS="$scratch/events" GH_EVENTS="$scratch/gh-events" PATH="$scratch/bin:$PATH"

cat > "$scratch/bin/pre-commit" <<'STUB'
#!/usr/bin/env bash
skip=",${SKIP:-},"
for id in detect-private-key donotcommit pre-push-phpstan; do
    case "$skip" in *",$id,"*) continue ;; esac
    printf 'ran %s\n' "$id" >> "$EVENTS"
    if [ "$id" = detect-private-key ] && [ "${SECRET_FAIL:-0}" = 1 ]; then exit 1; fi
done
STUB
cat > "$scratch/bin/gh" <<'STUB'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$GH_EVENTS"
if [ "$1 $2" = 'pr list' ]; then echo 7; fi
STUB
cat > "$scratch/hooks/pre-push" <<'HOOK'
#!/usr/bin/env bash
exec python3 "$(git rev-parse --show-toplevel)/scripts/hooks/pre-push.py" "$@"
HOOK
chmod +x "$scratch/bin/"* "$scratch/hooks/pre-push"

origin="$scratch/origin.git"
repo="$scratch/repo"
git init -q --bare --initial-branch=main "$origin"
git init -q --initial-branch=main "$repo"
mkdir -p "$repo/scripts/hooks"
cp "$root/scripts/hooks/pre-push.py" "$root/scripts/hooks/pre-commit.py" "$repo/scripts/hooks/"
cat > "$repo/.pre-commit-config.yaml" <<'CONFIG'
repos:
  - repo: local
    hooks:
      - id: detect-private-key
        name: secrets
        entry: 'true'
        language: system
      - id: donotcommit
        name: donotcommit
        entry: 'true'
        language: system
      - id: pre-push-phpstan
        name: analysis
        entry: 'true'
        language: system
CONFIG
printf '* -text\n' > "$repo/.gitattributes"
git -C "$repo" add .
git -C "$repo" commit -qm base
git -C "$repo" remote add origin "$origin"
git -C "$repo" push -q origin main
git -C "$repo" checkout -qb feature/turbo
printf 'change\n' > "$repo/changed.txt"
git -C "$repo" add changed.txt
git -C "$repo" commit -qm change
sha=$(git -C "$repo" rev-parse HEAD)

fail() { printf 'FAIL: %s\n' "$1" >&2; [ -f "$EVENTS" ] && cat "$EVENTS" >&2; exit 1; }
push() { git -C "$repo" -c core.hooksPath="$scratch/hooks" push -q origin "$@"; }

# A failing secrets scan refuses a turbo push and starts no deferred job.
if SECRET_FAIL=1 TURBO=1 push feature/turbo 2> "$scratch/err"; then fail 'a failing secrets scan let a turbo push through'; fi
grep -qx 'ran detect-private-key' "$EVENTS" || fail 'the secrets scan did not run'
[ -z "$(git -C "$origin" ls-remote --heads . feature/turbo)" ] || fail 'the remote received a commit whose secrets scan failed'
[ ! -d "$HOME/.local/state/turbo-push" ] || fail 'a refused push started deferred checks'

# The switch file turns turbo on with no environment variable.
: > "$EVENTS"
mkdir -p "$XDG_CONFIG_HOME/capell"
touch "$XDG_CONFIG_HOME/capell/turbo"
push feature/turbo
before=$(cat "$EVENTS")
grep -qx 'ran detect-private-key' <<< "$before" || fail 'the secrets scan did not run before the push'
grep -qx 'ran donotcommit' <<< "$before" || fail 'a guard hook did not run before the push'
! grep -qx 'ran pre-push-phpstan' <<< "$before" || fail 'the slow analysis ran before the push'

log="$HOME/.local/state/turbo-push/feature%2Fturbo-$sha.log"
for ((i = 0; i < 200; i++)); do
    grep -q '^EXIT=' "$log" 2> /dev/null && break
    sleep 0.1
done
grep -qx 'EXIT=0' "$log" || { cat "$log" >&2 2> /dev/null; fail 'the deferred checks did not finish cleanly'; }
after=$(tail -n +"$(( $(wc -l <<< "$before") + 1 ))" "$EVENTS")
grep -qx 'ran pre-push-phpstan' <<< "$after" || fail 'the slow analysis did not run after the push'
! grep -qx 'ran detect-private-key' <<< "$after" || fail 'the deferred run repeated the pre-push checks'
[ "$(grep -c '^pr comment 7' "$GH_EVENTS")" = 1 ] || fail 'the deferred result was not reported exactly once'

# Without turbo nothing is deferred.
rm "$XDG_CONFIG_HOME/capell/turbo"
: > "$EVENTS"
printf 'more\n' >> "$repo/changed.txt"
git -C "$repo" commit -qam more
push feature/turbo
grep -qx 'ran pre-push-phpstan' "$EVENTS" || fail 'a normal push skipped the analysis'

# A preserved legacy hook cannot be separated, so turbo is refused.
printf '#!/usr/bin/env bash\nexit 0\n' > "$repo/.git/hooks/pre-push.legacy"
chmod +x "$repo/.git/hooks/pre-push.legacy"
printf 'again\n' >> "$repo/changed.txt"
git -C "$repo" commit -qam again
if TURBO=1 push feature/turbo 2> "$scratch/err"; then fail 'turbo ran with an inseparable legacy hook'; fi
grep -q 'Refused turbo push' "$scratch/err" || fail 'the legacy refusal did not explain itself'
echo 'turbo push: OK'
