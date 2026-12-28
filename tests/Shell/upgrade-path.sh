#!/usr/bin/env bash
# The judgements scripts/upgrade-path.sh makes without a real site: which data changes count as
# a loss, which release it starts from, and that a failed command fails its step.
# Real steps (composer, artisan) are replaced with fake ones, so this runs in seconds.
# shellcheck disable=SC2030,SC2031 # each case sources the script in its own subshell on purpose
set -uo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
script="${UPGRADE_PATH_SCRIPT:-$root/scripts/upgrade-path.sh}"
database="$root/scripts/upgrade-path/database.php"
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

sqlite() { # database file, SQL
    # shellcheck disable=SC2016 # a PHP program, not shell text
    php -r '(new PDO("sqlite:" . $argv[1]))->exec($argv[2]);' "$1" "$2"
}

snapshot_after() { # name, SQL applied to a copy of the site
    cp "$scratch/site.sqlite" "$scratch/$1.sqlite"
    sqlite "$scratch/$1.sqlite" "$2"
    php "$database" snapshot "sqlite:$scratch/$1.sqlite" "$scratch/$1.json" >/dev/null
}

compare() { # name, allowed changes file
    php "$database" compare "$scratch/before.json" "$scratch/$1.json" "${2:-$scratch/none.json}" >"$scratch/$1.out" 2>&1
}

echo '{"tables": {}, "columns": {}}' >"$scratch/none.json"
sqlite "$scratch/site.sqlite" "
    CREATE TABLE pages (id INTEGER PRIMARY KEY, title TEXT, summary TEXT, site_id INTEGER);
    CREATE INDEX pages_site ON pages (site_id);
    INSERT INTO pages (title, summary, site_id) VALUES ('Home', 'Welcome', 1), ('About', 'Us', 1), ('Contact', NULL, 1);
    CREATE TABLE cache (key TEXT, value TEXT);
    INSERT INTO cache VALUES ('a', 'b');
"
php "$database" snapshot "sqlite:$scratch/site.sqlite" "$scratch/before.json" >/dev/null

snapshot_after added "ALTER TABLE pages ADD COLUMN subtitle TEXT; CREATE TABLE redirects (id INTEGER); INSERT INTO pages (title) VALUES ('News');"
compare added
check 'an upgrade that only adds tables, columns and rows passes' 0 $?

snapshot_after dropped-column "ALTER TABLE pages DROP COLUMN summary;"
compare dropped-column
check 'a dropped populated column fails' 1 $?
contains 'the dropped column is named' "$scratch/dropped-column.out" 'pages.summary has gone'

snapshot_after dropped-table "DROP TABLE pages;"
compare dropped-table
check 'a dropped table fails' 1 $?

snapshot_after deleted-rows "DELETE FROM pages WHERE title = 'About';"
compare deleted-rows
check 'deleted rows fail' 1 $?
contains 'the row loss is counted' "$scratch/deleted-rows.out" '3 before, 2 after'

snapshot_after blanked "UPDATE pages SET summary = NULL;"
compare blanked
check 'values blanked in a kept column fail' 1 $?

echo '{"tables": {"cache": "store is cleared"}, "columns": {"pages.summary": "moved to page blocks"}}' >"$scratch/allowed.json"
snapshot_after declared "ALTER TABLE pages DROP COLUMN summary; DELETE FROM cache;"
compare declared "$scratch/allowed.json"
check 'a removal declared in the allowed changes passes' 0 $?
compare deleted-rows "$scratch/allowed.json"
check 'an allowed change does not excuse a different loss' 1 $?

echo '{"tables": {}, "columns": {}, "renamed_tables": {"pages": {"to": "documents", "reason": "renamed"}}}' >"$scratch/allowed-rename.json"
snapshot_after renamed "ALTER TABLE pages RENAME TO documents;"
compare renamed "$scratch/allowed-rename.json"
check 'a declared rename that keeps the rows passes' 0 $?
compare renamed
check 'an undeclared rename fails as a dropped table' 1 $?
snapshot_after renamed-lossy "ALTER TABLE pages RENAME TO documents; DELETE FROM documents WHERE title = 'About';"
compare renamed-lossy "$scratch/allowed-rename.json"
check 'a declared rename still fails when rows are lost' 1 $?
contains 'the loss is counted under the new name' "$scratch/renamed-lossy.out" 'documents lost rows: 3 before, 2 after'
compare dropped-table "$scratch/allowed-rename.json"
check 'a declared rename fails when the new table is missing' 1 $?

# An upgrade deleted one-value settings on purpose, and the check counted only rows, so it could
# either refuse the whole upgrade or, with the table declared, miss any other setting that went.
echo '{"tables": {}, "columns": {}, "removed_rows": {"settings": {"key": ["group", "name"], "rows": [
    {"key": ["admin", "hide_info_banner"], "reason": "fixed in code"},
    {"key": ["admin", "never_stored"], "reason": "fixed in code"},
    {"key": ["admin", "retired_empty"], "reason": "fixed in code"},
    {"key": ["a", "b.c"], "reason": "a name with a dot"}
]}}}' >"$scratch/allowed-rows.json"
sqlite "$scratch/settings.sqlite" "
    CREATE TABLE settings (id INTEGER PRIMARY KEY, \"group\" TEXT, name TEXT, payload TEXT);
    INSERT INTO settings (\"group\", name, payload) VALUES ('admin', 'hide_info_banner', 'false'), ('admin', 'brand_name', '\"Field Office\"'), ('frontend', 'theme', '\"default\"'),
        ('admin', 'retired_empty', NULL), ('a.b', 'c', 'x'), ('a', 'b.c', 'y');
"
php "$database" snapshot "sqlite:$scratch/settings.sqlite" "$scratch/settings-before.json" "$scratch/allowed-rows.json" >/dev/null
settings_after() { # name, SQL applied to a copy of the settings database
    cp "$scratch/settings.sqlite" "$scratch/$1.sqlite"
    sqlite "$scratch/$1.sqlite" "$2"
    php "$database" snapshot "sqlite:$scratch/$1.sqlite" "$scratch/$1.json" "$scratch/allowed-rows.json" >/dev/null
    php "$database" compare "$scratch/settings-before.json" "$scratch/$1.json" "$scratch/allowed-rows.json" >"$scratch/$1.out" 2>&1
}
settings_after declared-row "DELETE FROM settings WHERE name = 'hide_info_banner'; INSERT INTO settings (\"group\", name, payload) VALUES ('admin', 'header_items', '[]');"
check 'a declared row removal passes' 0 $?
settings_after undeclared-row "DELETE FROM settings WHERE name IN ('hide_info_banner', 'brand_name'); INSERT INTO settings (\"group\", name, payload) VALUES ('admin', 'a', '1'), ('admin', 'b', '1');"
check 'a row that was not declared fails, although other rows were added' 1 $?
contains 'the undeclared row is named' "$scratch/undeclared-row.out" 'row admin / brand_name of table settings has gone'
settings_after blanked-row "DELETE FROM settings WHERE name = 'hide_info_banner'; UPDATE settings SET payload = NULL WHERE name = 'theme';"
check 'a declared removal does not excuse a blanked value in a kept row' 1 $?
# A removed row that held no payload took no payload value, so it must not excuse one blanked elsewhere.
settings_after empty-removal "DELETE FROM settings WHERE name = 'retired_empty'; UPDATE settings SET payload = NULL WHERE name = 'theme';"
check 'a removed row with an empty column does not excuse a value blanked in that column' 1 $?
contains 'the blanked column is named' "$scratch/empty-removal.out" 'column settings.payload lost values'
settings_after collision "DELETE FROM settings WHERE \"group\" = 'a.b' AND name = 'c';"
check 'a declared key is not matched by another row whose values join to the same text' 1 $?
contains 'the row with the look-alike key is named' "$scratch/collision.out" 'row a.b / c of table settings has gone'
settings_after plain-removal "DELETE FROM settings WHERE name = 'hide_info_banner';"
php "$database" compare "$scratch/settings-before.json" "$scratch/plain-removal.json" "$scratch/none.json" >"$scratch/plain-removal.out" 2>&1
check 'the same removal fails when the allowed changes do not declare it' 1 $?

# The HTML cache lists the models behind every page it renders, including pages it refuses to store.
# Regenerating the stored pages drops the list of a page with no copy, which read as lost site data.
# A page that stays stored keeps every link it had. One that is cleared goes with all its links and is
# stored again by the end of the upgrade: an extension that empties the store on purpose read as lost data.
echo '{"tables": {}, "columns": {}, "stored_page_links": {"links": {"key": ["url", "type", "model"], "reason": "a page with no copy has nothing to refresh"}}}' >"$scratch/allowed-links.json"
sqlite "$scratch/links.sqlite" "
    CREATE TABLE links (id INTEGER PRIMARY KEY, url TEXT, type TEXT, model INTEGER, note TEXT);
    INSERT INTO links (url, type, model, note) VALUES ('/', 'page', 1, 'x'), ('/', 'theme', 1, NULL), ('/about', 'page', 2, 'x'), ('/live', 'page', 3, 'x'), ('/live', 'theme', 1, NULL);
"
links_snapshot() { # name, JSON list of the pages with a stored copy
    echo "$2" >"$scratch/$1-stored.json"
    php "$database" snapshot "sqlite:$scratch/$1.sqlite" "$scratch/$1.json" "$scratch/allowed-links.json" "$scratch/$1-stored.json" >/dev/null
}
links_after() { # name, pages with a stored copy, SQL applied to a copy of the links database
    cp "$scratch/links.sqlite" "$scratch/$1.sqlite"
    sqlite "$scratch/$1.sqlite" "$3"
    links_snapshot "$1" "$2"
    php "$database" compare "$scratch/links.json" "$scratch/$1.json" "$scratch/allowed-links.json" >"$scratch/$1.out" 2>&1
}
links_snapshot links '["/", "/about"]'
links_after live-page '["/", "/about"]' "DELETE FROM links WHERE url = '/live';"
check 'links of a page that had no stored copy may go' 0 $?
php "$database" compare "$scratch/links.json" "$scratch/live-page.json" "$scratch/none.json" >"$scratch/live-undeclared.out" 2>&1
check 'the same links are a loss when the allowed changes do not declare the table' 1 $?
links_after lost-link '["/", "/about"]' "DELETE FROM links WHERE url = '/' AND type = 'theme'; INSERT INTO links (url, type, model, note) VALUES ('/about', 'theme', 1, 'x'), ('/about', 'site', 1, 'x');"
check 'a stored page that lost a link fails, although other pages gained links' 1 $?
contains 'the stored page and its link are named' "$scratch/lost-link.out" 'stored page / lost its link in table links (url / type / model: / / theme / 1)'
links_after unstored-page '["/"]' "UPDATE links SET note = 'y' WHERE url = '/about';"
check 'a page stored before and not after fails, although its links remain' 1 $?
contains 'the page that is no longer stored is named' "$scratch/unstored-page.out" 'page /about was stored before the upgrade and is not stored now'
links_after cleared-page '["/"]' "DELETE FROM links WHERE url = '/about';"
check 'a page cleared with all its links passes, because it is made again' 0 $?
links_after cleared-store '[]' "DELETE FROM links;"
check 'a store cleared whole passes' 0 $?
links_after copy-without-list '["/", "/about"]' "DELETE FROM links;"
check 'copies left behind without their links fail, because nothing would refresh them' 1 $?
contains 'the copy left behind is named' "$scratch/copy-without-list.out" 'stored page /about lost its link'
php "$database" compare "$scratch/links.json" "$scratch/cleared-store.json" "$scratch/none.json" >"$scratch/cleared-undeclared.out" 2>&1
check 'an emptied table that is not declared as a list of stored pages is a loss' 1 $?
stored_again() { # name of the snapshot taken once the upgrade is finished
    php "$database" stored-again "$scratch/links.json" "$scratch/$1.json" "$scratch/allowed-links.json" >"$scratch/$1-again.out" 2>&1
}
links_after made-again '["/", "/about"]' "UPDATE links SET note = 'new';"
stored_again made-again
check 'pages stored again after the upgrade pass' 0 $?
stored_again cleared-store
check 'a store that stays empty after the upgrade fails' 1 $?
contains 'the page that did not come back is named' "$scratch/cleared-store-again.out" 'page /about was stored before the upgrade and was not stored again'
stored_again copy-without-list
check 'a page stored again without a link fails' 1 $?
links_after blanked-link '["/", "/about"]' "DELETE FROM links WHERE url = '/live'; UPDATE links SET note = NULL WHERE url = '/about';"
check 'links that may go do not excuse a value blanked in a kept row' 1 $?
cp "$scratch/links.json" "$scratch/links-kept.json"
links_snapshot links '[]'
links_after nothing-stored '[]' "DELETE FROM links WHERE url = '/live';"
check 'links are not excused when no page at all was found stored' 1 $?
php "$database" snapshot "sqlite:$scratch/live-page.sqlite" "$scratch/live-page.json" "$scratch/allowed-links.json" >/dev/null
php "$database" compare "$scratch/links-kept.json" "$scratch/live-page.json" "$scratch/allowed-links.json" >"$scratch/stored-unknown.out" 2>&1
check 'links are not excused when a snapshot does not say which pages are stored' 1 $?

php "$database" pick-column "$scratch/before.json" "$scratch/none.json" >"$scratch/pick.out" 2>&1
check 'a droppable populated column is found for the seeded fault' 'pages summary' "$(cat "$scratch/pick.out")"

bash "$script" --database oracle >"$scratch/engine.out" 2>&1
check 'unknown database engine exits 2' 2 $?
bash "$script" --driver mariadb >"$scratch/driver.out" 2>&1
check 'a Laravel driver without a MariaDB server exits 2' 2 $?
bash "$script" --inject nonsense >"$scratch/inject.out" 2>&1
check 'unknown fault exits 2' 2 $?
bash "$script" --from latest >"$scratch/from.out" 2>&1
check 'a --from that is not a released version exits 2' 2 $?

latest="$(
    # shellcheck source=/dev/null
    source "$script"
    echo '{"versions": ["dev-main", "1.x-dev", "v1.1.0-beta1", "v1.0.9", "v1.0.79", "v1.0.10"]}' | latest_stable_version
)"
check 'the starting release is the newest stable one, not a branch or pre-release' '1.0.79' "$latest"

fake_ok() { echo 'fine'; }
fake_masked() {
    false
    echo 'a later command succeeded'
}

run_fake() { # summary file, steps...
    local summary="$1"
    shift
    (
        # shellcheck source=/dev/null
        source "$script"
        parse_args --summary "$summary" --core-path "$root" --workdir "$scratch/work"
        prepare_workdir
        STEPS=("$@")
        run_pipeline
    )
}

run_fake "$scratch/ok.md" 'First step|fake_ok' 'Second step|fake_ok' >"$scratch/ok.out" 2>&1
check 'passing steps exit 0' 0 $?
contains 'summary reports the pass' "$scratch/ok.md" 'PASSED'

run_fake "$scratch/masked.md" 'Masked step|fake_masked' 'Never reached|fake_ok' >"$scratch/masked.out" 2>&1
check 'a step whose middle command fails exits 1 although its last command succeeded' 1 $?
contains 'the failed step is marked' "$scratch/masked.md" '| Masked step | failed |'
contains 'later steps are marked skipped' "$scratch/masked.md" '| Never reached | skipped |'

(
    # shellcheck source=/dev/null
    source "$script"
    parse_args --core-path "$root"
    printf '%s\n' "${STEPS[@]}"
) >"$scratch/steps-default.out" 2>&1
contains 'a normal run ends by proving a broken step is caught' "$scratch/steps-default.out" 'step_proof_broken_step'
contains 'a normal run ends by proving a destructive migration is caught' "$scratch/steps-default.out" 'step_proof_destructive_migration'

# A new site starts without the theme's sample pages, so the check adds them itself. Without them
# it would have too few public pages to show that an upgrade broke one.
mkdir -p "$scratch/sample-app/routes" "$scratch/sample-app/storage/app"
(
    # shellcheck source=/dev/null
    source "$script"
    parse_args --core-path "$root" --workdir "$scratch/sample-work"
    prepare_workdir
    APP_DIR="$scratch/sample-app"
    artisan() {
        printf '%s\n' "$*" >>"$scratch/sample-calls"
        [[ "$*" != *--help* ]] || echo '--admin-email'
    }
    step_install_demo_site
) >"$scratch/sample.out" 2>&1
check 'the demo site step passes' 0 $?
contains 'the demo site is given the sample pages an upgrade could break' "$scratch/sample-calls" 'capell:theme-foundation-demo --no-interaction --site=Upgrade Path Check'
contains 'the demo site has the name its sample pages are added to' "$scratch/sample-calls" '--site-name=Upgrade Path Check'

# The upgrade runs the Composer commands the upgrade guide prints, read from the guide itself.
mkdir -p "$scratch/guide-app/storage/logs" "$scratch/guide-bin"
echo '{"require": {"capell-app/core": "1.0.91", "capell-app/installer": "^1.0"}}' >"$scratch/guide-app/composer.json"
cat >"$scratch/guide-bin/composer" <<'COMPOSER'
#!/usr/bin/env bash
printf '%s\n' "$*" >>"$COMPOSER_CALLS"
[[ "$1" == "show" ]] && echo '{"versions": ["1.999.0"]}'
exit 0
COMPOSER
chmod +x "$scratch/guide-bin/composer"
follow_guide() { # name, guide
    (
        # shellcheck source=/dev/null
        source "$script"
        parse_args --core-path "$root" --workdir "$scratch/guide-work-$1"
        prepare_workdir
        APP_DIR="$scratch/guide-app"
        mkdir -p "$scratch/guide-core-$1/docs/operations"
        printf '%s\n' "$2" >"$scratch/guide-core-$1/docs/operations/upgrading.md"
        # shellcheck disable=SC2329 # only the guide of the fake Core is read
        path_repository_json() { echo '{}'; }
        # shellcheck disable=SC2329
        foundation_packages() { echo capell-app/core; }
        # shellcheck disable=SC2034 # read by the sourced script
        CORE_PATH="$scratch/guide-core-$1"
        export COMPOSER_CALLS="$scratch/guide-calls-$1.txt"
        PATH="$scratch/guide-bin:$PATH"
        step_update_composer
    ) >"$scratch/guide-$1.out" 2>&1
}
follow_guide real "$(cat "$root/docs/operations/upgrading.md")"
check 'the commands of the upgrade guide run' 0 $?
check 'the guide removes the retired installer, then updates every Capell package in one step' \
    "remove capell-app/installer --no-update update capell-app/* --with-all-dependencies" \
    "$(grep -E '^(remove|update) ' "$scratch/guide-calls-real.txt" | tr '\n' ' ' | sed 's/ $//')"
follow_guide other $'## Standard flow\n\n```bash\ncomposer update acme/one\nphp artisan up\n```\n\n## Later\n\n```bash\ncomposer update acme/two\n```'
check 'another command in the guide is the one that runs' 'update acme/one' "$(grep -E '^(remove|update) ' "$scratch/guide-calls-other.txt")"
follow_guide empty $'## Standard flow\n\nNothing here.'
check 'a guide without a Composer command fails the upgrade' 1 $?
for command in 'php artisan down' 'php artisan capell:upgrade --force' 'npm ci' 'php artisan capell:frontend-after-install --apply' 'php artisan up' 'php artisan capell:runtime-refresh'; do
    contains "the standard flow prints $command" <(sed -n '/^## Standard flow/,/^## Going back/p' "$root/docs/operations/upgrading.md") "$command"
done

# The published site was made from the skeleton's development branch. Once that branch dropped the
# installer the published release depends on, the published release no longer installed at all.
(
    # shellcheck source=/dev/null
    source "$script"
    parse_args --core-path "$root" --workdir "$scratch/published-work"
    prepare_workdir
    APP_DIR="$scratch/published-app"
    mkdir -p "$APP_DIR"
    touch "$APP_DIR/.env.example"
    # shellcheck disable=SC2329 # replace the network and install steps around create-project
    resolve_from_version() { FROM=1.0.91; }
    # shellcheck disable=SC2329
    configure_database() { :; }
    # shellcheck disable=SC2329
    installed_core_version() { echo 1.0.91; }
    # shellcheck disable=SC2329
    composer() { printf '%s\n' "$*" >>"$scratch/published-calls.txt"; }
    step_create_published_app
) >"$scratch/published.out" 2>&1
check 'the published site is created' 0 $?
if grep '^create-project' "$scratch/published-calls.txt" | grep -q -- '--stability=dev'; then
    printf 'FAIL the published site is created from the development skeleton\n'
    failures=$((failures + 1))
else
    printf 'ok   the published site is created from the released skeleton\n'
fi

# The closing proof must see the column the seeded migration dropped, not any other loss: a data
# check that always reported something else would otherwise pass as able to catch the fault.
destructive_proof() { # what the data check reports
    (
        # shellcheck source=/dev/null
        source "$script"
        parse_args --core-path "$root" --workdir "$scratch/proof-work"
        prepare_workdir
        # shellcheck disable=SC2329 # replace the real steps step_proof_destructive_migration calls
        run_destructive_migration() { :; }
        # shellcheck disable=SC2329
        snapshot_site() { :; }
        # shellcheck disable=SC2329
        database_dsn() { :; }
        # shellcheck disable=SC2329
        database_tool() {
            case "$1" in
                pick-column) echo 'pages summary' ;;
                compare)
                    echo "$reported"
                    return 1
                    ;;
            esac
        }
        reported="$1"
        step_proof_destructive_migration
    )
}
destructive_proof 'LOST: column pages.summary has gone (2 values before the upgrade)' >"$scratch/proof-seen.out" 2>&1
check 'the proof passes when the dropped column is reported' 0 $?
destructive_proof 'LOST: table links links stored pages, but a snapshot does not say which pages are stored' >"$scratch/proof-other.out" 2>&1
check 'the proof fails when only another loss is reported' 1 $?

sign_in_case() { # status before the upgrade, status after it
    (
        # shellcheck source=/dev/null
        source "$script"
        parse_args --core-path "$root" --workdir "$scratch/sign-in-work"
        prepare_workdir
        printf '%s' "$1" >"$EVIDENCE_DIR/sign-in-before"
        # shellcheck disable=SC2329 # replace the real steps step_sign_in_as_before calls
        start_server() { :; }
        # shellcheck disable=SC2329
        stop_server() { :; }
        # shellcheck disable=SC2329
        sign_in_status() { printf '%s' "$after_status"; }
        after_status="$2"
        step_sign_in_as_before
    )
}
sign_in_case 200 200 >"$scratch/sign-in-ok.out" 2>&1
check 'an administrator who signs in before and after passes' 0 $?
sign_in_case 200 500 >"$scratch/sign-in-broken.out" 2>&1
check 'a sign-in the upgrade breaks fails' 1 $?
sign_in_case 500 500 >"$scratch/sign-in-already.out" 2>&1
check 'a sign-in that already fails on the published release fails the run' 1 $?
contains 'the published release is named as the cause' "$scratch/sign-in-already.out" 'already fails on the published release'

# A tiny site whose pages can be changed between the "before" and "after" requests.
cat >"$scratch/router.php" <<'ROUTER'
<?php
$pages = json_decode(file_get_contents(__DIR__ . '/site.json'), true);
$page = $pages[parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)] ?? [404, 'Not found'];
http_response_code($page[0]);
echo '<html><head><title>', $page[1], '</title></head><body><a href="/about">About</a></body></html>';
ROUTER
site() { # JSON map of path to [status, title]
    printf '%s' "$1" >"$scratch/site.json"
}
recheck() { # name, allowed changes file
    php "$pages" recheck "http://127.0.0.1:$site_port" "$scratch/pages.json" "${2:-$scratch/none.json}" public >"$scratch/$1.out" 2>&1
}
pages="$root/scripts/upgrade-path/pages.php"
site_port="${UPGRADE_PATH_TEST_PORT:-8497}"
site '{"/": [200, "Home"], "/about": [200, "About us"], "/gone": [404, "Not found"]}'
php -S "127.0.0.1:$site_port" "$scratch/router.php" >"$scratch/site.log" 2>&1 &
site_pid=$!
trap 'kill "$site_pid" 2>/dev/null; rm -rf "$scratch"' EXIT
for _ in $(seq 1 50); do
    curl -s -o /dev/null "http://127.0.0.1:$site_port/" && break
    sleep 0.1
done
printf '/gone\n' >"$scratch/seeds.txt"
php "$pages" crawl "http://127.0.0.1:$site_port" "$scratch/pages.json" /admin "$scratch/seeds.txt" >"$scratch/crawl.out" 2>&1
contains 'the crawl follows a link to a page no seed names' "$scratch/crawl.out" 'page /about "About us"'

recheck unchanged
check 'an unchanged site passes, including its designed 404' 0 $?

site '{"/": [200, "Home"], "/about": [500, "Server Error"], "/gone": [404, "Not found"]}'
recheck broken-page
check 'a page that rendered before and errors after fails' 1 $?
contains 'the broken page is named' "$scratch/broken-page.out" 'FAIL /about (status 500)'

echo '{"pages": {"/about": "page retired with the team section"}}' >"$scratch/allowed-pages.json"
recheck retired-page "$scratch/allowed-pages.json"
check 'a page retired on purpose and declared passes' 0 $?

site '{"/": [200, "Home"], "/about": [200, ""], "/gone": [404, "Not found"]}'
recheck lost-title
check 'a page that renders without the title it had fails' 1 $?

site '{"/": [200, "Home"], "/about": [200, "About us"], "/gone": [500, "Server Error"]}'
recheck missing-page-errors
check 'a 404 that became a server error fails' 1 $?

# A server that dies on one request must stop the check there and say how it ended, not fail every
# later page with status 0. The fake artisan starts a PHP server that kills itself on /boom.
cat >"$scratch/mortal-router.php" <<'ROUTER'
<?php
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/boom') {
    posix_kill(getmypid(), SIGKILL);
}
http_response_code(200);
echo '<html><head><title>Fine</title></head></html>';
ROUTER
mkdir -p "$scratch/mortal-app"
cat >"$scratch/mortal-app/artisan" <<ARTISAN
<?php
preg_match('/--port=(\d+)/', implode(' ', \$argv), \$port);
passthru('exec php -S 127.0.0.1:' . \$port[1] . ' $scratch/mortal-router.php');
ARTISAN
mortal_port="$((site_port + 1))"
printf '{"/": {"status": 200, "title": "Fine", "problem": null}, "/boom": {"status": 200, "title": "Fine", "problem": null}, "/after": {"status": 200, "title": "Fine", "problem": null}}' >"$scratch/mortal-before.json"
(
    # shellcheck source=/dev/null
    source "$script"
    parse_args --core-path "$root" --workdir "$scratch/mortal-work" --port "$mortal_port"
    prepare_workdir
    APP_DIR="$scratch/mortal-app"
    start_server || exit 5
    pages_tool recheck "http://127.0.0.1:$mortal_port" "$scratch/mortal-before.json" "$scratch/none.json" public
    status=$?
    stop_server
    exit "$status"
) >"$scratch/mortal.out" 2>&1
check 'a server that dies mid-run fails the check with exit 3' 3 $?
contains 'the request that got no answer is named' "$scratch/mortal.out" 'SERVER STOPPED ANSWERING at http://127.0.0.1:'"$mortal_port"'/boom'
contains 'the server is reported as no longer running or exited' "$scratch/mortal.out" '== the server stopped answering =='
if grep -q '/after' "$scratch/mortal.out"; then
    printf 'FAIL the check went on to pages after the server died\n'
    failures=$((failures + 1))
else
    printf 'ok   the check stops at the first page the dead server could not answer\n'
fi

if ((failures > 0)); then
    printf '%d check(s) failed\n' "$failures"
    exit 1
fi
printf 'all checks passed\n'
