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
export BLOCK_DIR="$scratch/block" CAPELL_TURBO_SUPERSEDE_POLL_SECONDS=0.5
mkdir -p "$BLOCK_DIR"

cat > "$scratch/bin/pre-commit" <<'STUB'
#!/usr/bin/env bash
skip=",${SKIP:-},"
for id in detect-private-key donotcommit pre-push-phpstan; do
    case "$skip" in *",$id,"*) continue ;; esac
    printf 'ran %s\n' "$id" >> "$EVENTS"
    # Stands for a deferred check queued for a heavy slot: it waits while a block file names the head it checks.
    if [ "$id" = pre-push-phpstan ] && head=$(git rev-parse HEAD 2>/dev/null) && [ -e "$BLOCK_DIR/$head" ]; then
        printf 'waiting %s\n' "$head" >> "$EVENTS"
        while [ -e "$BLOCK_DIR/$head" ]; do sleep 0.1; done
        printf 'ran blocked %s\n' "$head" >> "$EVENTS"
    fi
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

# A deferred job whose branch moves on while it waits for a heavy slot stops, posts nothing and frees the queue
# (2026-12-08: six of ten queued Core deferred jobs were for superseded heads). A newer turbo push stops it at once.
wait_for() { # pattern file: up to 20 s
    for ((i = 0; i < 200; i++)); do grep -q "$1" "$2" 2> /dev/null && return 0; sleep 0.1; done
    return 1
}
commit() { printf '%s\n' "$1" >> "$repo/changed.txt"; git -C "$repo" commit -qam "$1"; git -C "$repo" rev-parse HEAD; }
older=$(commit older)
touch "$BLOCK_DIR/$older"
push feature/turbo
wait_for "^waiting $older" "$EVENTS" || fail 'the older deferred job never reached its queued check'
newer=$(commit newer)
push feature/turbo
older_log="$HOME/.local/state/turbo-push/feature%2Fturbo-$older.log"
newer_log="$HOME/.local/state/turbo-push/feature%2Fturbo-$newer.log"
wait_for '^EXIT=' "$older_log" || fail 'a newer push did not stop the deferred job for the older head'
grep -qx "Turbo deferred checks for $older: superseded by $newer; no result posted." "$older_log" || { cat "$older_log" >&2; fail 'the superseded job did not say what superseded it'; }
grep -qx 'EXIT=75' "$older_log" || fail 'the superseded job did not exit as not run'
{ wait_for '^EXIT=' "$newer_log" && grep -qx 'EXIT=0' "$newer_log"; } || { cat "$newer_log" >&2; fail 'the newer head was not checked'; }
! grep -q "ran blocked $older" "$EVENTS" || fail "the superseded job's queued check went on to run"
! grep -q "$older" "$GH_EVENTS" || fail 'the superseded job posted a result'
[ "$(grep -c "for $newer: exit 0" "$GH_EVENTS")" = 1 ] || fail 'the newer head was not reported exactly once'

# The head moved by a push that defers nothing: the waiting job sees it on the remote and stops.
waiting=$(commit waiting)
touch "$BLOCK_DIR/$waiting"
push feature/turbo
wait_for "^waiting $waiting" "$EVENTS" || fail 'the deferred job never reached its queued check'
rm "$XDG_CONFIG_HOME/capell/turbo"
moved=$(commit moved)
push feature/turbo
waiting_log="$HOME/.local/state/turbo-push/feature%2Fturbo-$waiting.log"
wait_for '^EXIT=' "$waiting_log" || fail 'a job whose branch moved kept waiting'
grep -qx "Turbo deferred checks for $waiting: superseded by $moved; no result posted." "$waiting_log" || { cat "$waiting_log" >&2; fail 'the job did not stop when its branch moved'; }
! grep -q "$waiting" "$GH_EVENTS" || fail 'the superseded job posted a result'
rm -f "$BLOCK_DIR/$older" "$BLOCK_DIR/$waiting"
touch "$XDG_CONFIG_HOME/capell/turbo"

# A PHP checkout with no vendor/ (a light worktree) cannot run the slow checks: the job says it did not run, posts
# that, and never reports a failure (2026-12-08: a missing vendor/bin/pest was posted as "exit 1").
printf '{}\n' > "$repo/composer.json"
git -C "$repo" add composer.json
light=$(commit light)
push feature/turbo 2> "$scratch/err"
grep -q 'no vendor/' "$scratch/err" || fail 'the push did not warn that the deferred checks cannot run'
light_log="$HOME/.local/state/turbo-push/feature%2Fturbo-$light.log"
wait_for '^EXIT=' "$light_log" || fail 'the deferred job for a checkout with no vendor/ did not finish'
grep -qx 'EXIT=75' "$light_log" || { cat "$light_log" >&2; fail 'a checkout with no vendor/ was not reported as not run'; }
grep -q "^pr comment 7 .*for $light did not run: this checkout has no vendor/" "$GH_EVENTS" || fail 'the not-run result was not posted'
! grep -q "for $light: exit" "$GH_EVENTS" || fail 'a checkout with no vendor/ posted a pass or failure'
git -C "$repo" rm -q composer.json
git -C "$repo" commit -qm 'no composer'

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
