#!/usr/bin/env bash
# Time a fresh Capell app from `composer create-project` to its first HTTP 200.
#
# Usage:
#   scripts/first-page-timing.sh [options]
#
# Options:
#   --core-path DIR     Checked-out Core monorepo to install from (default: this repository).
#                       Its packages/* directories are added as path repositories, so the
#                       code under test is what gets installed.
#   --skeleton NAME     Skeleton package for create-project (default: capell-app/capell-skeleton).
#   --budget SECONDS    Fail when the timed steps take longer than this (default: 300).
#   --port PORT         Port for `php artisan serve` on 127.0.0.1 (default: 8000).
#   --workdir DIR       Scratch directory for the app and logs (default: a new temp directory,
#                       removed after a passing run and kept after a failing one).
#   --summary FILE      Append the markdown timing table here
#                       (default: $GITHUB_STEP_SUMMARY when set, otherwise only printed).
#   --minimal           Install only Core, Admin, Frontend and the Foundation theme
#                       (--packages=capell-app/admin,capell-app/frontend --theme=foundation).
#   --preset NAME       Run capell:install --preset=NAME (a site type such as marketing), as a new user's first install.
#   --publish           Publish the new site's draft pages straight after capell:install, so they are live
#                       when the install step ends (what Publish in the admin does).
#   --memory-peak MB    Install with PHP's own default of memory_limit=128M and without OPcache, stop after
#                       capell:install, and fail when any of its processes needed more than this many megabytes.
#   --released-skeleton Create the app from the newest tagged skeleton release, as `composer create-project` resolves it
#                       for a new user today, instead of the skeleton's development branch. Catches a broken release.
#   --keep              Keep the generated app after the run.
#   -h, --help          Show this help.
#
# Steps timed: create-project, dependency install (Core from the path repository, the rest
# from Packagist) with the skeleton's post-create scripts, capell:install, starting the server, and the first GET /.
# Dependencies other than the Core monorepo packages come from Packagist, so the run measures
# what a new user gets with the Core change applied. The default SQLite .env is left alone and
# database.sqlite is created by the installer. Admin credentials are generated per run.
#
# Exit codes: 0 within budget, 1 a step failed or the budget was exceeded, 2 usage error,
# 3 a required tool is missing.
#
# Local run:  heavy run -w 2 first-page -- scripts/first-page-timing.sh
# Test:       bash tests/Shell/first-page-timing.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

CORE_PATH="$(cd "$SCRIPT_DIR/.." && pwd)"
SKELETON="capell-app/capell-skeleton"
BUDGET=300
PORT=8000
WORKDIR=""
SUMMARY="${GITHUB_STEP_SUMMARY:-}"
KEEP=0
MINIMAL=0
PRESET=""
PUBLISH=0
RELEASED_SKELETON=0
MEMORY_PEAK=""
# Higher than any released 1.x, so every ^1.0.x constraint in the Packagist packages accepts it.
PATH_VERSION="1.999.0"

STEPS=(
    "composer create-project|step_create_project"
    "Install dependencies (Core from path)|step_install_dependencies"
    "Run capell:install|step_install"
    "Start php artisan serve|step_start_server"
    "GET / returns 200 and renders|step_first_page"
    "GET /admin/login returns 200|step_admin_login"
    "The administrator signs in and the dashboard returns 200|step_admin_sign_in"
)

AUTO_WORKDIR=0
APP_DIR=""
LOG_DIR=""
ROWS=()
TOTAL_MS=0
FAILED_STEP=""

usage_error() {
    printf 'first-page-timing: %s\n' "$1" >&2
    printf 'Run with --help for usage.\n' >&2
    exit 2
}

print_help() {
    sed -n '2,/^$/p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'
}

parse_args() {
    while (($# > 0)); do
        case "$1" in
            -h | --help)
                print_help
                exit 0
                ;;
            --keep)
                KEEP=1
                shift
                ;;
            --minimal)
                MINIMAL=1
                shift
                ;;
            --publish)
                PUBLISH=1
                shift
                ;;
            --released-skeleton)
                RELEASED_SKELETON=1
                shift
                ;;
            --core-path | --skeleton | --budget | --port | --workdir | --summary | --preset | --memory-peak)
                (($# >= 2)) || usage_error "$1 needs a value"
                case "$1" in
                    --core-path) CORE_PATH="$2" ;;
                    --skeleton) SKELETON="$2" ;;
                    --budget) BUDGET="$2" ;;
                    --port) PORT="$2" ;;
                    --workdir) WORKDIR="$2" ;;
                    --summary) SUMMARY="$2" ;;
                    --preset) PRESET="$2" ;;
                    --memory-peak) MEMORY_PEAK="$2" ;;
                esac
                shift 2
                ;;
            *)
                usage_error "unknown option: $1"
                ;;
        esac
    done

    [[ "$BUDGET" =~ ^[0-9]+$ && "$BUDGET" -gt 0 ]] || usage_error "--budget must be a positive whole number of seconds"
    [[ "$PORT" =~ ^[0-9]+$ && "$PORT" -ge 1 && "$PORT" -le 65535 ]] || usage_error "--port must be between 1 and 65535"
    if [[ -n "$MEMORY_PEAK" ]]; then
        [[ "$MEMORY_PEAK" =~ ^[0-9]+$ && "$MEMORY_PEAK" -gt 0 ]] || usage_error "--memory-peak must be a positive whole number of megabytes"
        STEPS=(
            "composer create-project|step_create_project"
            "Install dependencies (Core from path)|step_install_dependencies"
            "Run capell:install at 128 MB|step_install_at_default_memory"
            "No process needed more than $MEMORY_PEAK MB|step_memory_peaks"
        )
    fi
    [[ -d "$CORE_PATH/packages/core" ]] || usage_error "--core-path $CORE_PATH has no packages/core directory"
}

now_ms() {
    perl -MTime::HiRes=time -e 'printf "%d", time() * 1000'
}

format_seconds() {
    awk -v ms="$1" 'BEGIN { printf "%.1f s", ms / 1000 }'
}

require_tools() {
    local tool
    for tool in php composer curl perl awk openssl; do
        command -v "$tool" >/dev/null 2>&1 || {
            printf 'first-page-timing: %s is required but not installed\n' "$tool" >&2
            exit 3
        }
    done
}

# Every Node process this run starts (npm, vite) answers web-font requests from
# offline-fonts.mjs instead of the network: the skeleton's build downloads a font, and a slow
# font host is not a fault in the change under test. Quoted so a path with spaces still loads.
use_offline_fonts() {
    # shellcheck disable=SC2089,SC2090 # the quotes are for Node's NODE_OPTIONS parser, not the shell
    export NODE_OPTIONS="${NODE_OPTIONS:+$NODE_OPTIONS }--import \"$SCRIPT_DIR/offline-fonts.mjs\""
}

prepare_workdir() {
    if [[ -z "$WORKDIR" ]]; then
        WORKDIR="$(mktemp -d "${TMPDIR:-/tmp}/first-page-timing.XXXXXX")"
        AUTO_WORKDIR=1
    else
        mkdir -p "$WORKDIR"
    fi
    WORKDIR="$(cd "$WORKDIR" && pwd)"
    APP_DIR="$WORKDIR/app"
    LOG_DIR="$WORKDIR/logs"
    mkdir -p "$LOG_DIR"
}

# Steps run in subshells, so the server's process id is kept in a file.
stop_server() {
    local pid_file="$WORKDIR/server.pid" pid
    [[ -n "$WORKDIR" && -f "$pid_file" ]] || return 0
    pid="$(cat "$pid_file")"
    rm -f "$pid_file"
    # `php artisan serve` starts a child PHP server; stop both.
    pkill -P "$pid" 2>/dev/null || true
    kill "$pid" 2>/dev/null || true
}

cleanup() {
    stop_server
    if [[ "$KEEP" -eq 0 && -n "$APP_DIR" && -d "$APP_DIR" ]]; then
        rm -rf "$APP_DIR"
    fi
    if [[ "$AUTO_WORKDIR" -eq 1 && "$KEEP" -eq 0 && -z "$FAILED_STEP" && -n "$WORKDIR" ]]; then
        rm -rf "$WORKDIR"
    fi
}

path_repository_json() {
    local versions="" package name
    for package in "$CORE_PATH"/packages/*/; do
        name="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["name"] ?? "";' "${package}composer.json")"
        [[ -n "$name" ]] || continue
        versions="${versions:+$versions,}\"$name\":\"$PATH_VERSION\""
    done
    printf '{"type":"path","url":"%s/packages/*","options":{"symlink":false,"versions":{%s}}}' "$CORE_PATH" "$versions"
}

step_create_project() {
    # Scripts are deferred to the later steps so each phase is timed on its own.
    # shellcheck disable=SC2046 # an empty stability must add no argument
    composer create-project "$SKELETON" "$APP_DIR" \
        $(create_project_stability_args) --no-install --no-scripts --no-interaction --no-progress >"$LOG_DIR/create-project.log" 2>&1
}

# The skeleton's development branch by default; the newest tagged release with --released-skeleton.
create_project_stability_args() {
    ((RELEASED_SKELETON == 1)) || printf '%s' '--stability=dev'
    return 0
}

# A skeleton that requires a package this Core retired cannot install this Core: Core conflicts
# with it, so Composer refuses with a long resolution trace. Name the cause instead.
skeleton_requires_nothing_retired() {
    local retired
    retired="$(php "$CORE_PATH/scripts/retired-requirements.php" "$CORE_PATH" "$APP_DIR/composer.json")"
    [[ -z "$retired" ]] && return 0
    echo "the skeleton $SKELETON still requires $(echo "$retired" | tr '\n' ' ')which this Core retired and conflicts with."
    echo "Remove it from the skeleton's composer.json; a new project cannot install this Core until then."
    return 1
}

step_install_dependencies() {
    skeleton_requires_nothing_retired
    (
        cd "$APP_DIR"
        composer config --json repositories.capell-core "$(path_repository_json)"
        composer update --no-interaction --no-progress
        [[ -f .env ]] || cp .env.example .env
        composer run-script post-create-project-cmd --no-interaction
    ) >"$LOG_DIR/composer-install.log" 2>&1
}

step_install() {
    local email
    email="first-page-$(openssl rand -hex 4)@example.test"
    printf '%s' "$email" >"$WORKDIR/admin.email"
    (
        cd "$APP_DIR"
        # --admin-email creates the account with a generated password; the sign-in check uses its email only.
        # shellcheck disable=SC2046 # an empty profile must add no argument
        php artisan capell:install --no-interaction $(install_profile_args) \
            --url="http://127.0.0.1:$PORT" \
            --admin-email="$email" >"$LOG_DIR/install.log" 2>&1
        if ((PUBLISH == 1)); then
            # capell:install has no publish option; publish the draft pages as the new administrator,
            # the same transition Publish in the admin makes.
            # shellcheck disable=SC2016 # PHP code, expanded by PHP
            ADMIN_EMAIL="$email" php artisan tinker --execute='$model = config("auth.providers.users.model"); $actor = $model::query()->where("email", getenv("ADMIN_EMAIL"))->firstOrFail(); foreach (Capell\Core\Models\Page::query()->draft()->orderBy("id")->get() as $page) { $result = Capell\Core\Actions\Publishing\TransitionPublicationAction::run(new Capell\Core\Data\Publishing\PublicationTransitionRequestData(record: $page, transition: Capell\Core\Enums\Publishing\PublicationTransition::PublishNow, actor: $actor, now: Carbon\CarbonImmutable::now())); if (! in_array($result->outcome, [Capell\Core\Enums\Publishing\PublicationTransitionOutcome::Changed, Capell\Core\Enums\Publishing\PublicationTransitionOutcome::AlreadyCorrect], true)) { throw new RuntimeException("Could not publish ".$page->name); } }' >>"$LOG_DIR/install.log" 2>&1
        fi
    )
}

# A scan directory of its own reaches the processes the installer starts as well; -d would not.
step_install_at_default_memory() {
    mkdir -p "$WORKDIR/php"
    printf 'memory_limit=128M\nopcache.enable=0\nopcache.enable_cli=0\nauto_prepend_file="%s"\n' \
        "$SCRIPT_DIR/record-php-peak.php" >"$WORKDIR/php/zz-memory.ini"
    export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$WORKDIR/php" CAPELL_MEMORY_PEAKS="$WORKDIR/memory-peaks.tsv"
    step_install
}

step_memory_peaks() {
    check_memory_peaks "$WORKDIR/memory-peaks.tsv" "$MEMORY_PEAK" >"$LOG_DIR/memory-peaks.log"
}

# The heaviest processes first. A run that recorded nothing, or not at 128 MB, proves nothing and fails.
check_memory_peaks() { # file, most megabytes allowed
    local over
    [[ -s "$1" ]] || { echo "no memory peaks were recorded"; return 1; }
    sort -rn "$1" | head -n 15
    # The recorder leaves out what Composer starts, so every Capell command here is one the installer runs.
    if [[ -n "$(awk -F '\t' '$3 ~ /^capell:/ && $2 != "128M"' "$1")" ]]; then
        echo "a process of the installer did not run with memory_limit=128M"
        return 1
    fi
    grep -q 'capell:install' "$1" || { echo "capell:install is not among the recorded processes"; return 1; }
    over="$(awk -F '\t' -v most="$2" '$1 + 0 > most + 0 { print $3 " needed " $1 " MB" }' "$1")"
    [[ -z "$over" ]] || { printf 'more than %s MB:\n%s\n' "$2" "$over"; return 1; }
}

install_profile_args() {
    local args=()
    ((MINIMAL == 1)) && args+=(--packages=capell-app/admin,capell-app/frontend --theme=foundation)
    [[ -z "$PRESET" ]] || {
        # A released Core from before the rename still takes --preset.
        if php artisan capell:install --help 2>/dev/null | grep -q -- '--site-type'; then args+=("--site-type=$PRESET"); else args+=("--preset=$PRESET"); fi
    }
    printf '%s' "${args[*]-}"
    return 0
}

step_start_server() {
    if curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$PORT/"; then
        echo "port $PORT is already serving something else" >"$LOG_DIR/serve.log"
        return 1
    fi
    (cd "$APP_DIR" && exec php artisan serve --host=127.0.0.1 --port="$PORT" >"$LOG_DIR/serve.log" 2>&1) &
    local attempt pid=$!
    echo "$pid" >"$WORKDIR/server.pid"
    for attempt in $(seq 1 60); do
        kill -0 "$pid" 2>/dev/null || return 1
        if curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$PORT/"; then
            return 0
        fi
        sleep 0.5
    done
    echo "server did not answer within 30 s" >>"$LOG_DIR/serve.log"
    return 1
}

step_first_page() {
    local status type body="$LOG_DIR/first-page.html"
    status="$(curl -s -o "$body" -w '%{http_code} %{content_type}' --max-time 60 "http://127.0.0.1:$PORT/")"
    type="${status#* }"
    status="${status%% *}"
    printf 'status=%s content-type=%s bytes=%s\n' "$status" "$type" "$(wc -c <"$body" | tr -d ' ')" >"$LOG_DIR/first-page.log"
    [[ "$status" == "200" ]] || return 1
    [[ "$type" == text/html* ]] || return 1
    grep -qi '<html' "$body" || return 1
    grep -qi '</html>' "$body" || return 1
    if grep -qiE 'Whoops|Server Error|Stack trace' "$body"; then
        echo "response body looks like an error page" >>"$LOG_DIR/first-page.log"
        return 1
    fi
}

step_admin_login() {
    local status
    status="$(curl -s -o "$LOG_DIR/admin-login.html" -w '%{http_code}' --max-time 60 "http://127.0.0.1:$PORT/admin/login")"
    printf 'status=%s\n' "$status" >"$LOG_DIR/admin-login.log"
    [[ "$status" == "200" ]]
}

# Signs the installer's administrator in inside the application, which fires the login events the
# way a browser sign-in does (a listener that writes to a missing table fails here), then asks for
# the dashboard as that user.
step_admin_sign_in() {
    cat >"$LOG_DIR/sign-in.php" <<'PHP'
<?php
declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

require getcwd() . '/vendor/autoload.php';
$app = require getcwd() . '/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$request = Request::create('/admin', 'GET');
// Some providers resolve the request while booting, so it must be bound first.
$app->instance('request', $request);

try {
    $kernel->bootstrap();
    $model = config('auth.providers.users.model');
    $user = $model::query()->where('email', getenv('ADMIN_EMAIL'))->firstOrFail();
    Auth::guard('web')->login($user);
    // A new install may send the administrator to its first-run setup page. Follow redirects that stay
    // inside the admin; a redirect back to the sign-in page, or any error, is a failed sign-in.
    $path = '/admin';
    for ($hop = 0; $hop < 3; $hop++) {
        $response = $kernel->handle($hop === 0 ? $request : Request::create($path, 'GET'));
        $status = $response->getStatusCode();
        if ($status < 300 || $status >= 400) {
            break;
        }
        $path = (string) parse_url((string) $response->headers->get('Location'), PHP_URL_PATH);
        if (! str_starts_with($path, '/admin') || str_starts_with($path, '/admin/login')) {
            break;
        }
    }
} catch (Throwable $e) {
    // No success line is printed, which fails the step.
    fwrite(STDERR, 'sign-in failed: ' . $e::class . ': ' . $e->getMessage() . PHP_EOL);

    return;
}

echo 'dashboard path=' . $path . PHP_EOL;
echo 'dashboard status=' . $status . PHP_EOL;
PHP
    (cd "$APP_DIR" && ADMIN_EMAIL="$(cat "$WORKDIR/admin.email")" php "$LOG_DIR/sign-in.php") >"$LOG_DIR/admin-sign-in.log" 2>&1 || return 1
    # Laravel reports a bootstrap exception and may still exit 0, so the success line is the proof.
    grep -qx 'dashboard status=200' "$LOG_DIR/admin-sign-in.log"
}

write_summary() { # result line
    local table="" row
    table+=$'### First page timing\n\n'
    table+=$'| Step | Result | Time |\n|---|---|---|\n'
    for row in "${ROWS[@]+"${ROWS[@]}"}"; do
        table+="$row"$'\n'
    done
    table+="| **Total** | | **$(format_seconds "$TOTAL_MS")** (budget ${BUDGET} s) |"$'\n\n'
    table+="$1"$'\n'
    printf '%s\n' "$table"
    if [[ -n "$SUMMARY" ]]; then
        printf '%s\n' "$table" >>"$SUMMARY"
    fi
}

# Call this as a plain command, never inside `if`, `&&` or `||`: bash ignores `set -e` in those
# contexts, and a step whose middle command failed would then count as passed.
run_pipeline() {
    local entry label func start end elapsed status result="" budget_ms=$((BUDGET * 1000))
    local skipping=0
    ROWS=()
    TOTAL_MS=0
    FAILED_STEP=""

    for entry in "${STEPS[@]}"; do
        label="${entry%%|*}"
        func="${entry#*|}"
        if ((skipping)); then
            ROWS+=("| $label | skipped | |")
            continue
        fi
        printf '==> %s\n' "$label"
        start="$(now_ms)"
        # A plain subshell with `set -e`, not `if "$func"`: every failed command fails the step.
        set +e
        (
            set -e
            "$func"
        )
        status=$?
        set -e
        if ((status == 0)); then
            end="$(now_ms)"
            elapsed=$((end - start))
            TOTAL_MS=$((TOTAL_MS + elapsed))
            ROWS+=("| $label | ok | $(format_seconds "$elapsed") |")
            if ((TOTAL_MS > budget_ms)); then
                FAILED_STEP="$label"
                result="FAILED: the timed steps exceeded the ${BUDGET} s budget after \"$label\"."
                skipping=1
            fi
        else
            end="$(now_ms)"
            elapsed=$((end - start))
            TOTAL_MS=$((TOTAL_MS + elapsed))
            ROWS+=("| $label | failed | $(format_seconds "$elapsed") |")
            FAILED_STEP="$label"
            result="FAILED: \"$label\" failed. Logs: ${LOG_DIR:-not written}"
            skipping=1
        fi
    done

    if [[ -z "$result" ]]; then
        result="PASSED: first page served in $(format_seconds "$TOTAL_MS"), within the ${BUDGET} s budget."
        [[ -z "$MEMORY_PEAK" ]] || result="PASSED: installed at 128 MB; the largest process needed $(sort -rn "$WORKDIR/memory-peaks.tsv" 2>/dev/null | head -n 1 | cut -f 1) MB."
    fi
    write_summary "$result"

    if [[ -n "$FAILED_STEP" ]]; then
        local log
        if [[ -n "$LOG_DIR" ]]; then
            for log in "$LOG_DIR"/*.log; do
                [[ -f "$log" ]] || continue
                printf '\n--- tail of %s ---\n' "$log"
                tail -n 25 "$log"
            done
        fi
    fi
    [[ -z "$FAILED_STEP" ]]
}

main() {
    parse_args "$@"
    require_tools
    prepare_workdir
    use_offline_fonts
    trap cleanup EXIT
    run_pipeline
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
    main "$@"
fi
