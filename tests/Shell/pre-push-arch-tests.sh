#!/usr/bin/env bash
# A pushed commit that breaks an architecture or contract rule must be refused before it leaves the
# host: three Core PRs on 2026-12-08 passed their lane's tests and the deferred PHPStan check, then
# failed hosted CI on a fast Arch or contract test (#1677, #1684, #1685), and hosted CI is often
# billing-blocked. Real Pest runs a fixture rule against a fixture repository (its failure names the test
# in words, or as a method name when Pest reports for an agent); a fake heavy records
# the reservation. HOOK_UNDER_TEST overrides the hook (to prove the test fails without the fix).
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
hook="${HOOK_UNDER_TEST:-$root/scripts/guards/pre-push-arch-tests.sh}"
[ -f "$root/vendor/bin/pest" ] || { echo "FAIL: $root has no vendor/bin/pest; install Composer dependencies first" >&2; exit 1; }
scratch="$(mktemp -d)"
# Pest names a test's namespace after its path below the checkout, so the fixture lives in the
# ignored storage/ directory, under a name that is a valid namespace segment.
repo="$root/storage/PrePushArchFixture$$"
trap 'rm -rf "$scratch" "$repo"' EXIT
export GIT_AUTHOR_NAME=Test GIT_AUTHOR_EMAIL=test@example.test
export GIT_COMMITTER_NAME=Test GIT_COMMITTER_EMAIL=test@example.test
export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
fail() { printf 'FAIL: %s\n' "$1" >&2; exit 1; }

# Turbo defers the check with PHPStan, so its hook id must name a test and no safety word, and it
# must run at the pre-push stage.
python3 - "$root" <<'PY' || fail 'the hook is not registered as a deferred pre-push check'
import importlib.util, re, sys
from pathlib import Path
root = Path(sys.argv[1])
config = (root / '.pre-commit-config.yaml').read_text()
block = re.search(r'- id: (pre-push-arch[^\n]*)\n((?:\s{8}.*\n)+)', config)
assert block and 'scripts/guards/pre-push-arch-tests.sh' in block.group(2) and 'stages: [pre-push]' in block.group(2)
spec = importlib.util.spec_from_file_location('pre_push', root / 'scripts/hooks/pre-push.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
assert module.is_slow(block.group(1).strip())
PY

origin="$scratch/origin.git"
git init -q --bare --initial-branch=main "$origin"
git clone -q "$origin" "$repo" 2> /dev/null
mkdir -p "$repo/scripts/guards" "$repo/packages/demo/src" "$repo/packages/demo/tests/Arch" "$repo/packages/plain/src" "$repo/tests/Unit"
cp "$hook" "$repo/scripts/guards/pre-push-arch-tests.sh"
ln -s "$root/vendor" "$repo/vendor"
printf 'vendor\n' > "$repo/.gitignore"
cat > "$repo/phpunit.xml" <<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit bootstrap="vendor/autoload.php" colors="false">
    <testsuites><testsuite name="Fixture"><directory>packages</directory><directory>tests</directory></testsuite></testsuites>
</phpunit>
XML
printf '{}\n' > "$repo/composer.json"
# An Arch rule of the demo package, as CoreNamesNoOptionalPackagesTest is of Core's.
cat > "$repo/packages/demo/tests/Arch/DemoNamesNoOptionalPackageTest.php" <<'PHP'
<?php

declare(strict_types=1);

it('never names the optional package', function (): void {
    foreach (glob(dirname(__DIR__, 2) . '/src/*.php') as $file) {
        expect(file_get_contents($file))->not->toContain('Capell\\Optional\\');
    }
});
PHP
# A repository-wide contract, as LaravelActionsTraitContractTest is.
cat > "$repo/tests/Unit/PlainContractTest.php" <<'PHP'
<?php

declare(strict_types=1);

it('keeps every plain class final', function (): void {
    foreach (glob(dirname(__DIR__, 2) . '/packages/plain/src/*.php') as $file) {
        expect(file_get_contents($file))->not->toMatch('/^class /m');
    }
});
PHP
printf '<?php\n\nfinal class Demo {}\n' > "$repo/packages/demo/src/Demo.php"
printf '<?php\n\nfinal class Plain {}\n' > "$repo/packages/plain/src/Plain.php"
git -C "$repo" add .
git -C "$repo" -c core.hooksPath= commit -qm base
git -C "$repo" push -q origin HEAD:main
git -C "$repo" fetch -q origin

bin="$scratch/bin"
mkdir -p "$bin" "$scratch/home"
cat > "$bin/heavy" <<'FAKE'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$RECORD"
# heavy run -w <n> <label> -- <command...>
shift 5
exec "$@"
FAKE
chmod +x "$bin/heavy"
php_dir="$(dirname "$(command -v php)")"
[ -d /opt/homebrew/opt/php@8.4/bin ] && php_dir=/opt/homebrew/opt/php@8.4/bin

push() { # <branch> <file> <content>: commit the change on a new branch and run the hook; sets status
    git -C "$repo" checkout -q -B "$1" origin/main
    mkdir -p "$repo/$(dirname "$2")"
    printf '%s' "$3" > "$repo/$2"
    git -C "$repo" add "$2"
    git -C "$repo" -c core.hooksPath= commit -qm "$1"
    rm -f "$scratch/heavy"
    status=0
    (cd "$repo" && env -u HEAVY_SLOT_OWNER -u CAPELL_PRE_PUSH_ANALYSIS_BASE HOME="$scratch/home" RECORD="$scratch/heavy" \
        PATH="$bin:$php_dir:/usr/bin:/bin" PRE_COMMIT_REMOTE_BRANCH="refs/heads/$1" \
        bash scripts/guards/pre-push-arch-tests.sh < /dev/null) > "$scratch/out" 2>&1 || status=$?
}

# The miss: a commit in the demo package that names the optional package is refused before the push.
push names-optional packages/demo/src/Demo.php $'<?php\n\nfinal class Demo { public function a(): string { return Capell\\Optional\\Thing::class; } }\n'
[ "$status" != 0 ] || { cat "$scratch/out" >&2; fail 'a push that breaks the demo package Arch rule was not refused'; }
grep -q 'Refused push' "$scratch/out" || fail "the refusal does not say why: $(cat "$scratch/out")"
grep -qE 'never[ _]names[ _]the[ _]optional[ _]package' "$scratch/out" || fail "the failing rule is not named: $(cat "$scratch/out")"
grep -qx 'run -w 1 core-pre-push-arch -- php -d max_execution_time=0 -d pcov.enabled=0 vendor/bin/pest --compact --configuration=phpunit.xml packages/demo/tests/Arch tests/Unit/PlainContractTest.php' "$scratch/heavy" \
    || fail "heavy received '$(cat "$scratch/heavy" 2> /dev/null)', not weight 1 with the demo Arch tests and the contract tests"

# A repository-wide contract is checked whichever package a push changes.
push open-class packages/plain/src/Plain.php $'<?php\n\nclass Plain {}\n'
[ "$status" != 0 ] || { cat "$scratch/out" >&2; fail 'a push that breaks a contract test was not refused'; }
grep -qE 'keeps[ _]every[ _]plain[ _]class[ _]final' "$scratch/out" || fail "the failing contract is not named: $(cat "$scratch/out")"
if grep -q 'packages/demo/tests/Arch' "$scratch/heavy"; then fail 'the Arch tests of an unchanged package ran'; fi

# A change that keeps every rule passes, and shared test configuration runs every package's Arch tests.
push config phpunit.xml "$(cat "$repo/phpunit.xml")"$'\n<!-- a shared configuration change -->\n'
[ "$status" = 0 ] || { cat "$scratch/out" >&2; fail 'a push that keeps every rule was refused'; }
grep -q 'packages/demo/tests/Arch' "$scratch/heavy" || fail 'a shared test configuration change did not run every Arch suite'

# A tag push carries no branch code, so nothing runs.
rm -f "$scratch/heavy"
(cd "$repo" && env HOME="$scratch/home" RECORD="$scratch/heavy" PATH="$bin:$php_dir:/usr/bin:/bin" PRE_COMMIT_REMOTE_BRANCH=refs/tags/v1 \
    bash scripts/guards/pre-push-arch-tests.sh < /dev/null) > "$scratch/out" 2>&1 || fail 'a tag push was refused'
[ ! -e "$scratch/heavy" ] || fail 'a tag push ran the tests'

echo 'PASS: pre-push architecture and contract tests refuse a push that breaks a rule'
