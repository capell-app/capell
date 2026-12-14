#!/usr/bin/env bash

# A test run is refused before it starts when a path argument cannot be a test path: several paths joined into one
# argument (a quoted "a.php b.php", which a shell that does not split words passes through whole), or a relative
# path that exists nowhere. Without this the runner reports "no tests" or a missing file and exits as if it had run.
capell_assert_test_paths_usable() {
    local runner=0 skip_value=0 previous='' argument path
    for argument in "$@"; do
        if [ "$runner" = 0 ]; then
            case "$argument" in
                vendor/bin/pest|vendor/bin/phpunit|scripts/run-tests.php) runner=1 ;;
                test) if [ "$previous" = artisan ]; then runner=1; fi ;;
            esac
            previous="$argument"
            continue
        fi
        if [ "$skip_value" = 1 ]; then
            skip_value=0
            continue
        fi
        case "$argument" in
            --configuration|-c|--bootstrap|--filter|--testsuite|--group|--exclude-group) skip_value=1; continue ;;
        esac
        path="${argument#--path=}"
        case "$path" in
            -*) continue ;;
            *.php|tests/*|*/tests/*) ;;
            *) continue ;;
        esac
        case "$path" in
            *[[:space:]]*)
                echo "capell: refusing to run tests: one argument holds several paths ('$path'). Pass each path as its own argument." >&2
                return 2
                ;;
            /*) ;;
            *)
                if [ ! -e "$CAPELL_CHECKOUT_PATH/$path" ] && [ ! -e "${CAPELL_PUSH_SNAPSHOT:-$CAPELL_CHECKOUT_PATH}/$path" ]; then
                    echo "capell: refusing to run tests: '$path' does not exist in this checkout." >&2
                    return 2
                fi
                ;;
        esac
    done
}

# The container temporary directory cannot see the host's release lock. Keep
# the host lease alive for the complete Compose command and bypass only the
# container's duplicate lease, never the host gate.
capell_verification_command() {
    local scope="$1"
    shift
    capell_assert_test_paths_usable "$@" || return $?
    if [ "$scope" = full ]; then
        python3 "$CAPELL_CHECKOUT_PATH/scripts/testing/with-release-lock.py" -- "$@"
    else
        "$@"
    fi
}

# Run a command in the running container. A full-scope run goes through the guardian's Compose route, which owns
# the command inside the container: when a release is waiting for the host gate, the guardian cancels that command
# through its owner record instead of leaving it running after the host client has gone.
capell_verification_exec() {
    capell_assert_test_paths_usable "${@:2}" || return $?
    local scope="$1"
    shift
    if [ "$scope" = full ]; then
        python3 -B "$CAPELL_CHECKOUT_PATH/scripts/testing/with-release-lock.py" --compose "${compose_command[@]}" -- "$@"
    else
        "${compose_command[@]}" exec "$@"
    fi
}

capell_test_verification_scope() {
    local argument files=0 directories=0 skip_value=0
    for argument in "$@"; do
        if [ "$skip_value" = 1 ]; then
            skip_value=0
            continue
        fi
        case "$argument" in
            --configuration|-c|--bootstrap|--filter|--testsuite|--group|--exclude-group) skip_value=1 ;;
            tests/*.php|--path=tests/*.php|--path=*/tests/*.php) files=$((files + 1)) ;;
            --path=tests/*|--path=*/tests/*) directories=$((directories + 1)) ;;
            -*) continue ;;
            */tests/*.php) files=$((files + 1)) ;;
            tests/*|*/tests/*) directories=$((directories + 1)) ;;
            *) if [ -d "$argument" ]; then directories=$((directories + 1)); fi ;;
        esac
    done
    if [ "$files" = 1 ] && [ "$directories" = 0 ]; then
        printf 'focused\n'
    else
        printf 'full\n'
    fi
}

capell_composer_verification_scope() {
    local argument
    for argument in "$@"; do
        case "$argument" in
            -*) continue ;;
            run|run-script) continue ;;
            test*|preflight*|premerge:lanes|coverage*|release-contracts|security:contracts) printf 'full\n'; return ;;
            *) break ;;
        esac
    done
    printf 'focused\n'
}

capell_command_verification_scope() {
    case "${1:-}" in
        composer) shift; capell_composer_verification_scope "$@"; return ;;
        vendor/bin/pest|vendor/bin/phpunit) shift; capell_test_verification_scope "$@"; return ;;
    esac
    local argument previous=''
    for argument in "$@"; do
        case "$argument" in
            scripts/preflight.sh|scripts/preflight-all.php|scripts/run-preflight.php|scripts/run-pest-shards.php|scripts/run-package-unit-batch.php|scripts/run-test-all-matrix.php|capell-release-verification)
                printf 'full\n'; return ;;
            vendor/bin/pest|vendor/bin/phpunit|scripts/run-tests.php)
                capell_test_verification_scope "$@"; return ;;
            test)
                if [ "$previous" = artisan ]; then
                    capell_test_verification_scope "$@"; return
                fi
                ;;
        esac
        previous="$argument"
    done
    printf 'focused\n'
}
