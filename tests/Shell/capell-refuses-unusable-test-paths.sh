#!/usr/bin/env bash
# A test run with a path argument that cannot be a test path must be refused before anything starts: several paths
# passed as one quoted argument, or a path that does not exist. Both used to reach the runner, which reported no tests
# and exited as though it had run.
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd -P)"
export CAPELL_CHECKOUT_PATH="$root"
unset CAPELL_PUSH_SNAPSHOT || true
# shellcheck source=scripts/testing/release-lock-bridge.sh
source "$root/scripts/testing/release-lock-bridge.sh"
fail() { echo "FAIL: $1" >&2; exit 1; }

existing="$(cd "$root" && find tests -name '*Test.php' -not -path '*/Fixtures/*' | sed -n '1p;2p')"
first="$(echo "$existing" | sed -n 1p)"
second="$(echo "$existing" | sed -n 2p)"
[ -f "$root/$first" ] && [ -f "$root/$second" ] || fail 'the checkout has no two test files to use'

capell_assert_test_paths_usable vendor/bin/pest "$first" "$second" --compact || fail 'two separate existing paths were refused'
capell_assert_test_paths_usable vendor/bin/pest --filter 'some name with spaces' "$first" || fail 'a filter value was treated as a path'
capell_assert_test_paths_usable composer lint || fail 'a command that is not a test run was refused'

status=0
message="$(capell_assert_test_paths_usable vendor/bin/pest "$first $second" 2>&1)" || status=$?
[ "$status" = 2 ] || fail "a list of paths in one argument exited $status instead of being refused"
case "$message" in *'several paths'*) ;; *) fail "the refusal did not say why: $message" ;; esac

status=0
message="$(capell_assert_test_paths_usable vendor/bin/pest tests/Unit/DoesNotExistTest.php 2>&1)" || status=$?
[ "$status" = 2 ] || fail "a missing path exited $status instead of being refused"
case "$message" in *'does not exist'*) ;; *) fail "the refusal did not say why: $message" ;; esac

# The refusal happens before the command: nothing may run when a path is unusable.
marker="$(mktemp)"
rm -f "$marker"
status=0
capell_verification_command focused bash -c 'touch "$0"' "$marker" vendor/bin/pest "$first $second" > /dev/null 2>&1 || status=$?
[ "$status" = 2 ] || fail "the dispatch exited $status instead of refusing"
[ ! -e "$marker" ] || fail 'the command ran although its path argument was refused'
echo 'capell-refuses-unusable-test-paths: ok'
