#!/usr/bin/env bash
# Label a pull request ready-to-merge once its checks allow it, then wait for the merge queue to merge or eject it.
#
# usage: scripts/ship-pr.sh PR [REPO]
# An ejection is a pull request that was seen in the merge queue and no longer has a queue entry while still open;
# the timeline's removal-event count also moves when the queue rebuilds a group, so it is not used.
# exit:  0 merged, 2 ejected from the merge queue, 3 label lost, 4 checks never settled, 5 a check failed
#
# A pull request that runs the sharded Fast PR gate must pass all of its shards. A pull request whose scope runs no
# shards (scripts, docs) is labelled once every check that did run has passed, and says so. Environment overrides for
# tests and slow hosts: GH (the gh binary), SHIP_POLL_SECONDS (default 100, floored at SHIP_MIN_POLL_SECONDS=100 to stay inside the gh guard), SHIP_GATE_POLLS (default 120),
# SHIP_QUEUE_POLLS (default 300, polls allowed while the queue has not picked the pull request up yet),
# SHIP_QUEUE_CEILING_SECONDS (default 10800, total wait once the pull request has been seen enqueued, counted from labelling; the poll delay backs off
# from the poll delay by a quarter each poll up to SHIP_QUEUE_MAX_DELAY, default 300). A pull request that is still
# enqueued is never reported as unsettled or timed out before that ceiling.
set -u
PR=${1:?usage: ship-pr.sh PR [REPO]}
REPO=${2:-capell-app/capell}
GH=${GH:-gh}
POLL=${SHIP_POLL_SECONDS:-100}
# The gh guard refuses the same read more than 3 times in 5 minutes, so a poll closer than 76s trips it. Never go
# below this floor (tests set it to 0).
MIN_POLL=${SHIP_MIN_POLL_SECONDS:-100}
[ "$POLL" -lt "$MIN_POLL" ] && POLL=$MIN_POLL
GATE_POLLS=${SHIP_GATE_POLLS:-120}
QUEUE_POLLS=${SHIP_QUEUE_POLLS:-300}
QUEUE_CEILING=${SHIP_QUEUE_CEILING_SECONDS:-10800}
QUEUE_MAX_DELAY=${SHIP_QUEUE_MAX_DELAY:-300}

owner=${REPO%%/*}
name=${REPO##*/}
query='query($o:String!,$r:String!,$n:Int!){repository(owner:$o,name:$r){pullRequest(number:$n){mergeQueueEntry{state}}}}'
in_queue() {
  # Prints "yes" or "no"; prints nothing when the answer could not be read.
  entry=$("$GH" api graphql -f query="$query" -F o="$owner" -F r="$name" -F n="$PR" -q '.data.repository.pullRequest.mergeQueueEntry.state // "none"' 2>/dev/null) || return 0
  [ -z "$entry" ] && return 0
  [ "$entry" = none ] && echo no || echo yes
}

gate="unsettled"
for ((i = 0; i < GATE_POLLS; i++)); do
  out=$("$GH" pr checks "$PR" -R "$REPO" 2>/dev/null || true)
  if [ -n "$out" ]; then
    failed=$(printf '%s\n' "$out" | awk -F'\t' '$2 == "fail"')
    if [ -n "$failed" ]; then
      echo "CHECK FAILED $PR"
      printf '%s\n' "$failed"
      exit 5
    fi
    pending=$(printf '%s\n' "$out" | awk -F'\t' '$2 == "pending"' | wc -l | tr -d ' ')
    shards=$(printf '%s\n' "$out" | awk -F'\t' '$1 ~ /Fast PR gate.*shard/' | wc -l | tr -d ' ')
    shards_passed=$(printf '%s\n' "$out" | awk -F'\t' '$1 ~ /Fast PR gate.*shard/ && $2 == "pass"' | wc -l | tr -d ' ')
    if [ "$pending" = 0 ]; then
      if [ "$shards" -gt 0 ] && [ "$shards_passed" = "$shards" ]; then
        gate="all $shards shards passed"
        break
      fi
      if [ "$shards" = 0 ]; then
        gate="no shard checks for this pull request; every check that ran passed"
        break
      fi
    fi
  fi
  if [ "$(in_queue)" = yes ]; then
    gate="already in the merge queue"
    break
  fi
  sleep "$POLL"
done

if [ "$gate" = "unsettled" ]; then
  echo "CHECKS NEVER SETTLED $PR: still pending or absent after $GATE_POLLS polls"
  exit 4
fi

echo "GATE OK $PR: $gate"
"$GH" pr edit "$PR" -R "$REPO" --add-label ready-to-merge >/dev/null 2>&1 || { echo "LABEL FAILED $PR"; exit 5; }

seen_in_queue=0
waited=0
delay=$POLL
polls=0
while true; do
  sleep "$delay"
  # Count at least one second per poll so the ceiling holds even with a zero delay.
  waited=$((waited + (delay > 0 ? delay : 1)))
  [ "$seen_in_queue" = 1 ] || polls=$((polls + 1))
  state=$("$GH" pr view "$PR" -R "$REPO" --json state,labels -q '.state+" "+([.labels[].name]|join(","))' 2>/dev/null) || state=""
  case "$state" in
    MERGED*) echo "MERGED $PR"; exit 0 ;;
    "") ;;
    *ready-to-merge*) ;;
    *) echo "LABEL LOST $PR: $state"; exit 3 ;;
  esac
  queued=$(in_queue)
  if [ "$queued" = yes ]; then
    seen_in_queue=1
    # Back off while enqueued so a busy queue costs few requests.
    if [ "$delay" -gt 0 ] && [ "$delay" -lt "$QUEUE_MAX_DELAY" ]; then
      delay=$((delay * 5 / 4 + 1))
      [ "$delay" -gt "$QUEUE_MAX_DELAY" ] && delay=$QUEUE_MAX_DELAY
    fi
  elif [ "$queued" = no ] && [ "$seen_in_queue" = 1 ]; then
    echo "EJECTED $PR: it was in the merge queue and is not any more"
    exit 2
  fi
  if [ "$seen_in_queue" = 1 ]; then
    if [ "$waited" -ge "$QUEUE_CEILING" ]; then
      echo "QUEUE TIMEOUT $PR: still enqueued after ${waited}s"
      exit 4
    fi
  elif [ "$polls" -ge "$QUEUE_POLLS" ]; then
    echo "QUEUE TIMEOUT $PR"
    exit 4
  fi
done
