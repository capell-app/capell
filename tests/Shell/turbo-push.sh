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
unset TURBO SKIP HEAVY_SLOT_OWNER
export GIT_AUTHOR_NAME=Test GIT_AUTHOR_EMAIL=test@example.test
export GIT_COMMITTER_NAME=Test GIT_COMMITTER_EMAIL=test@example.test
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
export CAPELL_TEST_TURBO_PUSH_WAIT_SECONDS=20
mkdir -p "$HOME" "$scratch/bin" "$scratch/hooks"
export PR_COMMENTS="$scratch/pr-comments" EVENTS="$scratch/events" GH_EVENTS="$scratch/gh-events" PATH="$scratch/bin:$PATH"
export BLOCK_DIR="$scratch/block" CAPELL_TURBO_SUPERSEDE_POLL_SECONDS=0.5
mkdir -p "$BLOCK_DIR"

cat > "$scratch/bin/pre-commit" <<'STUB'
#!/usr/bin/env bash
skip=",${SKIP:-},"
for id in detect-private-key donotcommit pre-push-phpstan; do
    case "$skip" in *",$id,"*) continue ;; esac
    printf 'ran %s\n' "$id" >> "$EVENTS"
    if [ "$id" = pre-push-phpstan ]; then
        printf 'pest: %s\n' "$(cat vendor/bin/pest 2> /dev/null || echo missing)" >> "$EVENTS"
        if [ -L vendor ]; then printf 'vendor is a link\n' >> "$EVENTS"; fi
    fi
    # Stands for a deferred check queued for a heavy slot: it waits while a block file names the head it checks.
    if [ "$id" = pre-push-phpstan ] && head=$(git rev-parse HEAD 2>/dev/null) && [ -e "$BLOCK_DIR/$head" ]; then
        printf 'waiting %s\n' "$head" >> "$EVENTS"
        while [ -e "$BLOCK_DIR/$head" ]; do sleep 0.1; done
        printf 'ran blocked %s\n' "$head" >> "$EVENTS"
    fi
    if [ "$id" = detect-private-key ] && [ "${SECRET_FAIL:-0}" = 1 ]; then exit 1; fi
    # Fails the way pre-commit reports a failed hook.
    if [ "$id" = pre-push-phpstan ] && [ -e "$BLOCK_DIR/fail" ]; then printf 'analysis....Failed\n- hook id: pre-push-phpstan\n- exit code: 1\n'; exit 1; fi
done
STUB
cat > "$scratch/bin/gh" <<'STUB'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$GH_EVENTS"
if [ "$1 $2" = 'pr list' ]; then echo 7; fi
# The PR's comments, one JSON string per line, so `pr view` can show earlier results to the hook.
if [ "$1 $2" = 'pr comment' ]; then python3 -c 'import json,sys; print(json.dumps(sys.argv[1]))' "${@: -1}" >> "$PR_COMMENTS"; fi
if [ "$1 $2" = 'pr view' ]; then cat "$PR_COMMENTS" 2> /dev/null; fi
if [ "$1" = api ] && [ -e "$BLOCK_DIR/status-fails" ]; then exit 1; fi
STUB
# Composer: install writes a vendor/ matching composer.lock whose vendor/bin/pest names the lock it was installed for.
cat > "$scratch/bin/composer" <<'STUB'
#!/usr/bin/env bash
case "$1" in
    validate) exit 0 ;;
    dump-autoload) printf 'composer dump-autoload\n' >> "$EVENTS"; exit 0 ;;
    install)
        printf 'composer install\n' >> "$EVENTS"
        if [ -n "${COMPOSER_SLEEP:-}" ]; then sleep "$COMPOSER_SLEEP"; fi
        if [ "${COMPOSER_FAIL:-0}" = 1 ]; then echo 'Your requirements could not be resolved to an installable set of packages.' >&2; exit 2; fi
        python3 - <<'PYTHON'
import hashlib, json, os
lock = open('composer.lock', 'rb').read()
packages = json.loads(lock)['packages']
for package in packages:
    os.makedirs(f"vendor/{package['name']}", exist_ok=True)
    json.dump({'name': package['name']}, open(f"vendor/{package['name']}/composer.json", 'w'))
os.makedirs('vendor/composer', exist_ok=True)
os.makedirs('vendor/bin', exist_ok=True)
json.dump({'packages': packages}, open('vendor/composer/installed.json', 'w'))
open('vendor/bin/pest', 'w').write('installed for ' + hashlib.sha256(lock).hexdigest() + '\n')
PYTHON
        ;;
    *) exit 1 ;;
esac
STUB
cat > "$scratch/bin/heavy" <<'STUB'
#!/usr/bin/env bash
printf 'heavy %s\n' "$*" >> "$EVENTS"
while [ "$1" != -- ]; do shift; done
shift
exec "$@"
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
# A pass sets the turbo-deferred commit status and posts no comment.
[ "$(grep -c "^api repos/capell-app/capell/statuses/$sha -f state=success -f context=turbo-deferred" "$GH_EVENTS")" = 1 ] || fail 'the pass did not set the turbo-deferred status exactly once'
! grep -q '^pr comment' "$GH_EVENTS" || fail 'a passing deferred run posted a comment'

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
[ "$(grep -c "^api repos/capell-app/capell/statuses/$newer -f state=success" "$GH_EVENTS")" = 1 ] || fail 'the newer head was not reported exactly once'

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

# A failed deferred check is named in the comment, in the words merge-pr.sh reads, so the merger knows which to rerun.
touch "$BLOCK_DIR/fail"
failing=$(commit failing)
push feature/turbo
failing_log="$HOME/.local/state/turbo-push/feature%2Fturbo-$failing.log"
wait_for '^EXIT=' "$failing_log" || fail 'the failing deferred job did not finish'
rm "$BLOCK_DIR/fail"
grep -qx 'EXIT=1' "$failing_log" || { cat "$failing_log" >&2; fail 'a failed deferred check did not exit 1'; }
grep -q "for $failing: exit 1. Failed: pre-push-phpstan." "$GH_EVENTS" || { cat "$GH_EVENTS" >&2; fail 'the failure comment did not name the failed check'; }
grep -q "^api repos/capell-app/capell/statuses/$failing -f state=failure -f context=turbo-deferred -f description=Failed: pre-push-phpstan" "$GH_EVENTS" || fail 'the failure did not set the turbo-deferred status with a Failed: description'

# merge-pr.sh lets comments decide before it reads the status, so a pass after a failure comment on the same head must
# also be commented, or that head stays refused.
rerun=$(commit rerun-after-failure)
printf '%s\n' "\"Turbo deferred checks for $rerun: exit 1. Failed: pre-push-phpstan.\"" >> "$PR_COMMENTS"
push feature/turbo
rerun_log="$HOME/.local/state/turbo-push/feature%2Fturbo-$rerun.log"
wait_for '^EXIT=' "$rerun_log" || fail 'the rerun after a failure did not finish'
grep -q "^pr comment 7 .*for $rerun: exit 0" "$GH_EVENTS" || { cat "$GH_EVENTS" >&2; fail 'a pass after a failure comment was not commented'; }
grep -q "^api repos/capell-app/capell/statuses/$rerun -f state=success -f context=turbo-deferred -f description=Passed:" "$GH_EVENTS" || fail 'the pass did not set a Passed: status'

# If the status cannot be set, the pass is posted as a comment so it is never lost.
touch "$BLOCK_DIR/status-fails"
unset_status=$(commit status-unavailable)
push feature/turbo
unset_log="$HOME/.local/state/turbo-push/feature%2Fturbo-$unset_status.log"
wait_for '^EXIT=' "$unset_log" || fail 'the deferred job with no status access did not finish'
rm "$BLOCK_DIR/status-fails"
grep -qx 'EXIT=0' "$unset_log" || { cat "$unset_log" >&2; fail 'a failed status call changed the deferred result'; }
grep -q "^pr comment 7 .*for $unset_status: exit 0" "$GH_EVENTS" || fail 'a pass was lost when the status could not be set'

# A PHP checkout with no vendor/ (a light worktree) still runs the slow checks: the deferred job installs a vendor/
# for the pushed composer.lock once, into a cache keyed by the lock's sha256, then clones it into its snapshot
# (2026-12-08: builder pushes never ran pest, phpstan or the arch tests; they were posted as "did not run").
cache="$HOME/.cache/capell/vendor/capell"
lock_for() { printf '{"packages":[{"name":"acme/%s","version":"1.0.0","dist":{"type":"zip","reference":"%s"}}],"packages-dev":[]}\n' "$1" "$1"; }
hash_of() { shasum -a 256 "$1" | cut -d' ' -f1; }
deferred() { # sha: waits for the job and returns its log path in $job_log
    job_log="$HOME/.local/state/turbo-push/feature%2Fturbo-$1.log"
    wait_for '^EXIT=' "$job_log" || { cat "$job_log" >&2 2> /dev/null; fail "the deferred job for $1 did not finish"; }
}
printf 'vendor/\n' > "$repo/.gitignore"
printf '{}\n' > "$repo/composer.json"
lock_for first > "$repo/composer.lock"
first_hash=$(hash_of "$repo/composer.lock")
git -C "$repo" add .gitignore composer.json composer.lock
: > "$EVENTS"
light=$(commit light)
push feature/turbo 2> "$scratch/err"
grep -q 'no vendor/' "$scratch/err" || fail 'the push did not say the deferred checks provide a vendor/'
deferred "$light"
grep -qx 'EXIT=0' "$job_log" || { cat "$job_log" >&2; fail 'the deferred checks did not run in a checkout with no vendor/'; }
grep -qx 'heavy run -w 1 core-deferred-vendor -- .*composer install --no-interaction --no-scripts --prefer-dist' "$EVENTS" || fail 'composer install did not run under heavy at weight 1'
grep -qx "pest: installed for $first_hash" "$EVENTS" || fail 'the slow checks did not see vendor/bin/pest'
! grep -qx 'vendor is a link' "$EVENTS" || fail 'the snapshot vendor/ is a symlink'
grep -q "^api repos/capell-app/capell/statuses/$light -f state=success" "$GH_EVENTS" || fail 'the deferred result was not set as a pass'
! grep -q "for $light did not run" "$GH_EVENTS" || fail 'a provided vendor/ was still reported as not run'
cmp -s "$cache/$first_hash/composer.lock" "$repo/composer.lock" || fail 'the installed vendor/ was not cached under its lock hash'
[ ! -e "$repo/vendor" ] || fail 'the deferred checks wrote a vendor/ into the pushing checkout'
[ -z "$(find "$cache" -maxdepth 1 -name '.*' ! -name . )" ] || fail 'a staging directory was left in the cache'

# The same lock again: the cached vendor/ is cloned (with its autoloader regenerated) and composer install does not run.
# The cache is pruned on the way: leftovers of killed jobs older than an hour go, entries beyond four go, least
# recently used first, and the entry in use always stays.
aged() { python3 -c 'import os, sys, time; t = time.time() - float(sys.argv[2]); os.utime(sys.argv[1], (t, t))' "$1" "$2"; }
mkdir -p "$cache/.killed-staging/vendor" "$cache/.fresh-staging/vendor"
aged "$cache/.killed-staging" 7200
for n in 1 2 3 4 5; do mkdir -p "$cache/old$n/vendor"; aged "$cache/old$n" $((n * 86400)); done
aged "$cache/$first_hash" $((6 * 86400))
: > "$EVENTS"
again=$(commit again)
push feature/turbo 2> /dev/null
deferred "$again"
grep -qx 'EXIT=0' "$job_log" || { cat "$job_log" >&2; fail 'the deferred checks failed with a cached vendor/'; }
! grep -q 'composer install' "$EVENTS" || fail 'a cached vendor/ for the same lock was installed again'
grep -qx 'composer dump-autoload' "$EVENTS" || fail 'the cloned vendor/ kept the autoloader of another commit'
grep -qx "pest: installed for $first_hash" "$EVENTS" || fail 'the cached vendor/ was not used'
[ ! -e "$cache/.killed-staging" ] || fail 'a staging directory left by a killed job was not pruned'
[ -d "$cache/.fresh-staging" ] || fail 'a staging directory still in use was pruned'
[ -d "$cache/$first_hash" ] || fail 'the cache entry in use was pruned'
[ -d "$cache/old1" ] && [ -d "$cache/old3" ] && [ ! -e "$cache/old4" ] && [ ! -e "$cache/old5" ] || { ls -a "$cache" >&2; fail 'the cache was not capped at four entries, least recently used first'; }
rm -rf "$cache/.fresh-staging" "$cache"/old?

# A cache entry for a different lock hash is never used: a new lock installs its own vendor/.
: > "$EVENTS"
lock_for second > "$repo/composer.lock"
second_hash=$(hash_of "$repo/composer.lock")
bumped=$(commit bumped)
push feature/turbo 2> /dev/null
deferred "$bumped"
grep -qx 'EXIT=0' "$job_log" || { cat "$job_log" >&2; fail 'the deferred checks failed after a lock change'; }
grep -qx 'composer install' "$EVENTS" || fail 'a changed lock reused the cache entry of another lock'
grep -qx "pest: installed for $second_hash" "$EVENTS" || fail 'the slow checks ran against a stale vendor/'
[ -d "$cache/$first_hash" ] && [ -d "$cache/$second_hash" ] || fail 'each lock did not get its own cache entry'

# An entry stored under the right hash whose install differs from the lock (a stale or tampered copy) is not used either.
printf '{"packages":[]}\n' > "$cache/$second_hash/vendor/composer/installed.json"
: > "$EVENTS"
tampered=$(commit tampered)
push feature/turbo 2> /dev/null
deferred "$tampered"
grep -qx 'EXIT=0' "$job_log" || { cat "$job_log" >&2; fail 'the deferred checks failed after a stale cache entry'; }
grep -qx 'composer install' "$EVENTS" || fail 'a cache entry that differs from its lock was used'

# An entry whose vendor/ holds a link into a deleted worktree (it matches its lock, so only the link gives it away) is
# dropped and rebuilt, never cloned: every clone of it crashed on the dangling link.
ln -s "$scratch/deleted-worktree/vendor/filament/support" "$cache/$second_hash/vendor/dangling"
: > "$EVENTS"
dangling=$(commit dangling)
push feature/turbo 2> /dev/null
deferred "$dangling"
grep -qx 'EXIT=0' "$job_log" || { cat "$job_log" >&2; fail 'the deferred checks failed on a cache entry with a dangling link'; }
grep -qx 'composer install' "$EVENTS" || fail 'a cache entry with a dangling link was used instead of rebuilt'
[ ! -L "$cache/$second_hash/vendor/dangling" ] || fail 'the rebuilt cache entry still holds the dangling link'

# Only when no vendor/ can be installed does the job report "did not run", with Composer's error, never a failure.
lock_for third > "$repo/composer.lock"
: > "$EVENTS"
broken=$(commit broken)
COMPOSER_FAIL=1 push feature/turbo 2> /dev/null
deferred "$broken"
grep -qx 'EXIT=75' "$job_log" || { cat "$job_log" >&2; fail 'a failed install was not reported as not run'; }
# merge-pr.sh reads a status as not run only when its description starts "Not run" (an error alone reads as a failure).
grep -q "^api repos/capell-app/capell/statuses/$broken -f state=error -f context=turbo-deferred -f description=Not run: no vendor/" "$GH_EVENTS" || fail 'the not-run status did not start with Not run:'
grep -q "^pr comment 7 .*for $broken did not run: no vendor/ for this composer.lock (composer install .* failed (exit 2): Your requirements could not be resolved" "$GH_EVENTS" || fail 'the not-run result did not carry the composer error'
! grep -q "for $broken: exit" "$GH_EVENTS" || fail 'a failed install posted a pass or failure'
! grep -qx 'ran pre-push-phpstan' "$EVENTS" || fail 'the slow checks ran without a vendor/'

# A composer install that times out is the machine, not the commit: also "did not run", never a failure.
lock_for slow > "$repo/composer.lock"
slow=$(commit slow)
COMPOSER_SLEEP=5 CAPELL_TEST_VENDOR_INSTALL_TIMEOUT_SECONDS=1 push feature/turbo 2> /dev/null
deferred "$slow"
grep -qx 'EXIT=75' "$job_log" || { cat "$job_log" >&2; fail 'a composer install timeout was not reported as not run'; }
grep -q "^pr comment 7 .*for $slow did not run: no vendor/ for this composer.lock (composer install .* did not finish" "$GH_EVENTS" || fail 'the timeout was not posted as not run'
! grep -q "for $slow: exit" "$GH_EVENTS" || fail 'a composer install timeout posted a pass or failure'

# A light worktree whose lock matches the primary checkout's installed vendor/ clones the primary's, read-only.
lock_for primary > "$repo/composer.lock"
commit 'primary lock' > /dev/null
(cd "$repo" && COMPOSER_FAIL=0 composer install > /dev/null)
printf 'primary pest\n' > "$repo/vendor/bin/pest"
primary_before=$(find "$repo/vendor" -type f -exec shasum {} + | sort)
git -C "$repo" worktree add -q "$scratch/light" -b feature/light
light_tree=$(cd "$scratch/light" && pwd -P)
printf 'light\n' >> "$light_tree/changed.txt"
git -C "$light_tree" commit -qam 'from a light worktree'
light_sha=$(git -C "$light_tree" rev-parse HEAD)
: > "$EVENTS"
git -C "$light_tree" -c core.hooksPath="$scratch/hooks" push -q origin feature/light 2> /dev/null
job_log="$HOME/.local/state/turbo-push/feature%2Flight-$light_sha.log"
wait_for '^EXIT=' "$job_log" || fail 'the deferred job for the light worktree did not finish'
grep -qx 'EXIT=0' "$job_log" || { cat "$job_log" >&2; fail 'the light worktree did not get the primary vendor/'; }
grep -qx 'pest: primary pest' "$EVENTS" || fail "the primary checkout's matching vendor/ was not used"
! grep -q 'composer install' "$EVENTS" || fail 'composer install ran although the primary vendor/ matched'
[ ! -e "$light_tree/vendor" ] || fail 'the deferred checks wrote a vendor/ into the light worktree'
[ "$(find "$repo/vendor" -type f -exec shasum {} + | sort)" = "$primary_before" ] || fail "the primary checkout's vendor/ changed"
primary_hash=$(hash_of "$repo/composer.lock")
[ ! -e "$cache/$primary_hash" ] || fail "a copy of the primary checkout's vendor/ was cached"

# A symlinked vendor/ is never a source, in the primary checkout or in the cache: cloning the link would make
# dump-autoload write through it into another tree.
light_push() { # message: pushes a new commit from the light worktree and waits for its job
    printf '%s\n' "$1" >> "$light_tree/changed.txt"
    git -C "$light_tree" commit -qam "$1"
    light_sha=$(git -C "$light_tree" rev-parse HEAD)
    : > "$EVENTS"
    git -C "$light_tree" -c core.hooksPath="$scratch/hooks" push -q origin feature/light 2> /dev/null
    job_log="$HOME/.local/state/turbo-push/feature%2Flight-$light_sha.log"
    wait_for '^EXIT=' "$job_log" || fail "the deferred job for $1 did not finish"
    grep -qx 'EXIT=0' "$job_log" || { cat "$job_log" >&2; fail "the deferred checks for $1 did not pass"; }
}
mv "$repo/vendor" "$scratch/shared-vendor"
ln -s "$scratch/shared-vendor" "$repo/vendor"
light_push 'linked primary'
grep -qx 'composer install' "$EVENTS" || fail "a symlinked primary vendor/ was used"
grep -qx "pest: installed for $primary_hash" "$EVENTS" || fail 'the install for a linked primary did not reach the checks'
! grep -qx 'vendor is a link' "$EVENTS" || fail 'the snapshot vendor/ is a symlink'
[ "$(find "$scratch/shared-vendor" -type f -exec shasum {} + | sort | sed "s#$scratch/shared-vendor#$repo/vendor#")" = "$primary_before" ] || fail 'a linked vendor/ was written to'
rm -rf "$cache/$primary_hash/vendor"
ln -s "$scratch/shared-vendor" "$cache/$primary_hash/vendor"
light_push 'linked cache'
grep -qx 'composer install' "$EVENTS" || fail 'a cache entry whose vendor/ is a symlink was used'
! grep -qx 'vendor is a link' "$EVENTS" || fail 'the snapshot vendor/ is a symlink'
[ ! -L "$cache/$primary_hash/vendor" ] || fail 'the linked cache entry was kept'
git -C "$repo" worktree remove --force "$light_tree"
rm -rf "$repo/vendor" "$scratch/shared-vendor"
git -C "$repo" rm -q composer.json composer.lock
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
