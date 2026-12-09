#!/usr/bin/env bash
# Cancels merge-queue workflow runs whose merge group GitHub has already discarded.
#
# Merge-group runs share no concurrency group with the group that replaces them (concurrency is per
# ref, and cancel-in-progress is off so a live group is never cut short), so a discarded group's runs
# kept running and holding runner slots. A run is live only while its pull request is still in the
# merge queue and its gh-readonly-queue branch still exists; a stale branch of a long-gone pull
# request is not enough. Every other merge_group run, except this one, is cancelled, and force-
# cancelled when a plain cancel leaves it unfinished.
#
# Environment: GITHUB_REPOSITORY (owner/name), GITHUB_RUN_ID (this run, never cancelled),
# MERGE_QUEUE_BRANCH (default main), CANCEL_SETTLE_SECONDS (default 15), REMOTE_URL (default the
# repository's GitHub URL). Needs gh with a token that has actions: write.
set -euo pipefail

repo="${GITHUB_REPOSITORY:?GITHUB_REPOSITORY must be set}"
own_run="${GITHUB_RUN_ID:?GITHUB_RUN_ID must be set}"
queue_branch="${MERGE_QUEUE_BRANCH:-main}"
settle="${CANCEL_SETTLE_SECONDS:-15}"
remote="${REMOTE_URL:-https://github.com/${repo}.git}"

# List the runs before reading the queue: a group created after the queue was read would otherwise be
# listed but not known to be live, and cancelled.
runs=""
for status in queued in_progress waiting pending requested; do
    if ! found="$(gh api "repos/${repo}/actions/runs?event=merge_group&status=${status}&per_page=100" --paginate \
        --jq '.workflow_runs[] | "\(.id) \(.head_branch)"')"; then
        echo "::warning::Could not list ${status} merge_group runs; no run was cancelled."
        exit 0
    fi
    runs+="${found}"$'\n'
done

# Without the live queue we cannot tell a live group from a dead one, so cancel nothing.
# shellcheck disable=SC2016 # $owner, $name and $branch are GraphQL variables, not shell ones.
if ! live_prs="$(gh api graphql \
    -f query='query($owner: String!, $name: String!, $branch: String!) { repository(owner: $owner, name: $name) { mergeQueue(branch: $branch) { entries(first: 100) { totalCount nodes { pullRequest { number } } } } } }' \
    -F owner="${repo%%/*}" -F name="${repo#*/}" -F branch="$queue_branch" \
    --jq '.data.repository.mergeQueue.entries | .totalCount, .nodes[].pullRequest.number')"; then
    echo "::warning::Could not read the merge queue; no run was cancelled."
    exit 0
fi
# The first line is the queue's size. A queue longer than one page would hide live pull requests.
total="$(head -n 1 <<<"$live_prs")"
live_prs="$(tail -n +2 <<<"$live_prs")"
if ! [[ "$total" =~ ^[0-9]+$ ]] || [ "$total" -gt 100 ]; then
    echo "::warning::The merge queue holds ${total} entries, more than one page of 100; no run was cancelled."
    exit 0
fi

cancelled=0
kept=0
while read -r run_id branch; do
    [ -n "${run_id:-}" ] || continue
    if [ "$run_id" = "$own_run" ]; then
        continue
    fi

    pr=""
    if [[ "$branch" =~ ^gh-readonly-queue/[^/]+/pr-([0-9]+)- ]]; then
        pr="${BASH_REMATCH[1]}"
    fi

    if [ -n "$pr" ] && grep -qx "$pr" <<<"$live_prs"; then
        status=0
        git ls-remote --exit-code "$remote" "refs/heads/${branch}" >/dev/null 2>&1 || status=$?
        # Exit 2 is "no such ref"; anything else (a network error) is not proof the group is gone.
        if [ "$status" -ne 2 ]; then
            kept=$((kept + 1))
            continue
        fi
    fi

    echo "Cancelling run ${run_id} (${branch:-no branch}): its merge group is no longer in the queue."
    gh api -X POST "repos/${repo}/actions/runs/${run_id}/cancel" >/dev/null || true
    sleep "$settle"
    if [ "$(gh api "repos/${repo}/actions/runs/${run_id}" --jq .status 2>/dev/null || echo unknown)" != "completed" ]; then
        echo "Run ${run_id} is still not completed after cancel; force-cancelling it."
        gh api -X POST "repos/${repo}/actions/runs/${run_id}/force-cancel" >/dev/null || true
    fi
    cancelled=$((cancelled + 1))
done < <(sort -u <<<"$runs")

echo "Orphaned merge-queue runs cancelled: ${cancelled}; live runs kept: ${kept}."
