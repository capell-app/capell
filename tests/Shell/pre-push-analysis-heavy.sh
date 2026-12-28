#!/usr/bin/env bash
# The pre-push PHPStan run must go through the host heavy queue at the weight its
# configuration's worker cap calls for, run directly with a warning when no queue
# exists, and not be wrapped a second time inside an existing reservation. A fake composer stands in for PHPStan.
# HOOK_UNDER_TEST overrides the hook path (to prove the test fails without the fix).
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
hook="${HOOK_UNDER_TEST:-$root/scripts/guards/pre-push-analysis.sh}"
scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
export GIT_AUTHOR_NAME=Test GIT_AUTHOR_EMAIL=test@example.test
export GIT_COMMITTER_NAME=Test GIT_COMMITTER_EMAIL=test@example.test
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1

origin="$scratch/origin.git"
repo="$scratch/repo"
git init -q --bare --initial-branch=main "$origin"
git clone -q "$origin" "$repo" 2> /dev/null
mkdir -p "$repo/scripts/guards" "$repo/packages/demo"
cp "$hook" "$repo/scripts/guards/pre-push-analysis.sh"
cp "$root/scripts/guards/analysed-trees.sh" "$root/scripts/guards/with-trait-users.py" "$repo/scripts/guards/"
touch "$repo/README.md"
git -C "$repo" add .
git -C "$repo" -c core.hooksPath= commit -qm base
git -C "$repo" push -q origin HEAD:main
git -C "$repo" fetch -q origin
git -C "$repo" checkout -q -b feature
printf '<?php\n' > "$repo/packages/demo/Demo.php"
git -C "$repo" add packages/demo/Demo.php
git -C "$repo" -c core.hooksPath= commit -qm change

# A fake HOME hides the installed guard; fake heavy and composer record their arguments.
bin="$scratch/bin"
mkdir -p "$bin" "$scratch/home" "$scratch/rec"
cat > "$bin/heavy" <<'FAKE'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$RECORD/heavy"
# heavy run -w <n> <label> -- <command...>
shift 5
exec "$@"
FAKE
cat > "$bin/composer" <<'FAKE'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$RECORD/composer"
FAKE
chmod +x "$bin/heavy" "$bin/composer"

fail() { printf 'FAIL: %s\n' "$1" >&2; exit 1; }
run_hook() { # <PATH> [VAR=value...]
    local path="$1"
    shift
    rm -f "$scratch/rec/heavy" "$scratch/rec/composer"
    (cd "$repo" && env -u HEAVY_SLOT_OWNER HOME="$scratch/home" RECORD="$scratch/rec" PATH="$path" "$@" \
        bash scripts/guards/pre-push-analysis.sh < /dev/null) > "$scratch/out" 2>&1 \
        || { cat "$scratch/out" >&2; fail 'the hook exited non-zero'; }
}

# The hook's weight must match the worker cap of the configuration `composer analyze:diff`
# uses, so the two cannot drift apart again (a full gate for four workers serialised pushes).
config="$(python3 -c 'import json, re, sys; script = json.load(open(sys.argv[1]))["scripts"]["analyze:diff"]; print(re.search(r"--configuration=(\S+)", script).group(1))' "$root/composer.json")"
weight="$(python3 "$root/tests/Shell/lib/phpstan-worker-weight.py" "$root/$config")"

# The worker-cap reader's own cases: overrides, inherited caps, and every layout it refuses.
python3 -B "$root/tests/Shell/lib/phpstan-worker-weight.py" > "$scratch/reader" 2>&1 \
    || { cat "$scratch/reader" >&2; fail 'the worker-cap reader failed its own cases'; }
# One changed file: PHPStan runs one worker (one per two jobs of 20 files), so the push takes one slot, not the cap's.
run_hook "$bin:/usr/bin:/bin"
case "$(cat "$scratch/rec/heavy" 2> /dev/null)" in
    "run -w 1 core-pre-push-analysis -- "*) ;;
    *) fail "heavy received '$(cat "$scratch/rec/heavy" 2> /dev/null)' for one changed file, not weight 1 with label core-pre-push-analysis" ;;
esac
grep -q 'analyze:diff' "$scratch/rec/composer" || fail 'the analysis did not run under heavy'

# Sixty-one changed files make four jobs, so a second worker: the cap's weight.
for n in $(seq 1 60); do printf '<?php\n' > "$repo/packages/demo/More$n.php"; done
git -C "$repo" add packages/demo
git -C "$repo" -c core.hooksPath= commit -qm more
run_hook "$bin:/usr/bin:/bin"
case "$(cat "$scratch/rec/heavy" 2> /dev/null)" in
    "run -w $weight core-pre-push-analysis -- "*) ;;
    *) fail "heavy received '$(cat "$scratch/rec/heavy" 2> /dev/null)' for 61 changed files, not weight $weight (the worker cap of $config)" ;;
esac

# Without the heavy command the installed guard takes the run, at the same weight.
mkdir -p "$scratch/nobin" "$scratch/home/.local/share/heavy"
cp "$bin/composer" "$scratch/nobin/composer"
guard="$scratch/home/.local/share/heavy/heavy-slot.sh"
cat > "$guard" <<'FAKE'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$RECORD/heavy"
# heavy-slot.sh --weight <n> <label> <command...>
shift 3
exec "$@"
FAKE
chmod +x "$guard"
run_hook "$scratch/nobin:/usr/bin:/bin"
case "$(cat "$scratch/rec/heavy" 2> /dev/null)" in
    "--weight $weight core-pre-push-analysis "*) ;;
    *) fail "the installed guard received '$(cat "$scratch/rec/heavy" 2> /dev/null)', not weight $weight" ;;
esac
grep -q 'analyze:diff' "$scratch/rec/composer" || fail 'the analysis did not run under the installed guard'
rm "$guard"

run_hook "$bin:/usr/bin:/bin" HEAVY_SLOT_OWNER='{"root":"/tmp/x"}'
[ ! -e "$scratch/rec/heavy" ] || fail 'a hook inside a reservation was wrapped again'
grep -q 'analyze:diff' "$scratch/rec/composer" || fail 'the analysis did not run inside a reservation'

run_hook "$scratch/nobin:/usr/bin:/bin"
[ ! -e "$scratch/rec/heavy" ] || fail 'heavy ran though it is absent'
grep -q 'analyze:diff' "$scratch/rec/composer" || fail 'the analysis did not run without heavy'
grep -q 'unguarded' "$scratch/out" || fail 'no warning when no heavy queue exists'

# A changed trait is analysed with the class that uses it, although that class did not change.
git -C "$repo" checkout -q main
mkdir -p "$repo/packages/demo"
printf '<?php\nnamespace Demo;\nclass UsesThing { use HasThing; }\n' > "$repo/packages/demo/UsesThing.php"
git -C "$repo" add packages/demo/UsesThing.php
git -C "$repo" -c core.hooksPath= commit -qm user
git -C "$repo" push -q origin main
git -C "$repo" fetch -q origin
git -C "$repo" checkout -q -b trait
printf '<?php\nnamespace Demo;\ntrait HasThing {}\n' > "$repo/packages/demo/HasThing.php"
git -C "$repo" add packages/demo/HasThing.php
git -C "$repo" -c core.hooksPath= commit -qm trait
run_hook "$bin:/usr/bin:/bin"
grep -q 'packages/demo/UsesThing.php' "$scratch/rec/composer" || fail 'a changed trait was analysed without the class that uses it'

echo "PROOF: the pre-push analysis runs through the heavy queue at weight 1 for up to 60 files, and at weight $weight, the worker cap of $config, above that"
