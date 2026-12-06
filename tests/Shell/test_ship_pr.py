import os
from pathlib import Path
import stat
import subprocess
import tempfile
import unittest


SCRIPT = Path(__file__).resolve().parents[2] / 'scripts' / 'ship-pr.sh'

FAKE_GH = r'''#!/usr/bin/env bash
state="$FAKE_GH_DIR"
case "$1 $2" in
  "pr checks") cat "$state/checks" ;;
  "pr edit") echo "$*" >> "$state/calls" ;;
  "pr view") cat "$state/view" ;;
  "api graphql") cat "$state/ejections" ;;
esac
'''


class ShipPrTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='ship-pr-test-')
        self.addCleanup(self.temp.cleanup)
        self.dir = Path(self.temp.name)
        fake = self.dir / 'gh'
        fake.write_text(FAKE_GH)
        fake.chmod(fake.stat().st_mode | stat.S_IEXEC)
        (self.dir / 'view').write_text('OPEN ready-to-merge\n')
        (self.dir / 'ejections').write_text('QUEUED\n')

    def run_ship(self, checks, view='MERGED ', ejections='QUEUED', extra=None):
        (self.dir / 'checks').write_text(checks)
        (self.dir / 'view').write_text(view + '\n')
        (self.dir / 'ejections').write_text(ejections + '\n')
        return subprocess.run(
            ['bash', str(SCRIPT), '1'],
            env={**os.environ, 'GH': str(self.dir / 'gh'), 'FAKE_GH_DIR': str(self.dir),
                 'SHIP_POLL_SECONDS': '0', 'SHIP_GATE_POLLS': '3', 'SHIP_QUEUE_POLLS': '3', 'SHIP_MIN_POLL_SECONDS': '0', **(extra or {})},
            capture_output=True, text=True, timeout=60, check=False,
        )

    def labelled(self):
        calls = self.dir / 'calls'
        return calls.exists() and '--add-label ready-to-merge' in calls.read_text()

    def test_labels_a_pull_request_that_runs_no_shard_checks(self):
        result = self.run_ship('Content guards\tpass\t5s\tu\nPHP Quality (8.4)\tskipping\t0\tu\n')
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertTrue(self.labelled())
        self.assertIn('no shard checks', result.stdout)

    def test_labels_once_every_shard_has_passed(self):
        checks = ''.join(f'Fast PR gate / Test - L13.* - shard {n}/3\tpass\t5m\tu\n' for n in (1, 2, 3))
        result = self.run_ship(checks)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertTrue(self.labelled())
        self.assertIn('all 3 shards passed', result.stdout)

    def test_does_not_label_while_a_shard_is_pending(self):
        checks = 'Fast PR gate / Test - L13.* - shard 1/3\tpass\t5m\tu\nFast PR gate / Test - L13.* - shard 2/3\tpending\t0\tu\n'
        result = self.run_ship(checks, ejections='none')
        self.assertEqual(result.returncode, 4)
        self.assertFalse(self.labelled())
        self.assertIn('NEVER SETTLED', result.stdout)

    def test_does_not_label_when_any_check_failed(self):
        result = self.run_ship('Content guards\tpass\t5s\tu\nactionlint\tfail\t5s\tu\n')
        self.assertEqual(result.returncode, 5)
        self.assertFalse(self.labelled())
        self.assertIn('actionlint', result.stdout)

    def test_does_not_label_when_no_checks_exist_yet(self):
        result = self.run_ship('', ejections='none')
        self.assertEqual(result.returncode, 4)
        self.assertFalse(self.labelled())

    def test_reports_an_ejection_from_the_merge_queue(self):
        script = self.dir / 'gh'
        script.write_text(script.read_text().replace('cat "$state/ejections"', 'n=$(cat "$state/n" 2>/dev/null || echo 0); echo $((n+1)) > "$state/n"; [ "$n" = 0 ] && echo QUEUED || echo none'))
        result = self.run_ship('Content guards\tpass\t5s\tu\n', view='OPEN ready-to-merge')
        self.assertEqual(result.returncode, 2, result.stdout + result.stderr)
        self.assertIn('EJECTED', result.stdout)

    def test_a_queue_that_has_not_picked_the_pull_request_up_yet_is_not_an_ejection(self):
        result = self.run_ship('Content guards\tpass\t5s\tu\n', view='OPEN ready-to-merge', ejections='none')
        self.assertEqual(result.returncode, 4, result.stdout + result.stderr)
        self.assertNotIn('EJECTED', result.stdout)

    def counting_gh(self, queued_polls):
        # The pull request reports an enqueued merge-queue entry for queued_polls reads, then is MERGED.
        script = self.dir / 'gh'
        text = script.read_text()
        text = text.replace('"pr view") cat "$state/view" ;;', '"pr view") [ "$(cat "$state/n" 2>/dev/null || echo 0)" -gt %d ] && echo "MERGED " || echo "OPEN ready-to-merge" ;;' % queued_polls)
        text = text.replace('cat "$state/ejections"', 'n=$(cat "$state/n" 2>/dev/null || echo 0); echo $((n+1)) > "$state/n"; echo QUEUED')
        script.write_text(text)

    def test_keeps_waiting_while_enqueued_past_the_poll_limit_then_reports_merged(self):
        self.counting_gh(8)  # more than SHIP_QUEUE_POLLS=3
        result = self.run_ship('Content guards\tpass\t5s\tu\n', view='OPEN ready-to-merge')
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn('MERGED', result.stdout)

    def test_keeps_waiting_for_checks_while_already_enqueued(self):
        self.counting_gh(8)  # more than SHIP_GATE_POLLS=3, checks never settle
        result = self.run_ship('Fast PR gate / Test - shard 1/3\tpending\t0\tu\n', view='OPEN ready-to-merge')
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn('already in the merge queue', result.stdout)

    def test_gives_up_with_exit_4_when_still_enqueued_at_the_ceiling(self):
        self.counting_gh(1000)
        result = self.run_ship('Content guards\tpass\t5s\tu\n', view='OPEN ready-to-merge',
                               extra={'SHIP_POLL_SECONDS': '1', 'SHIP_QUEUE_MAX_DELAY': '1', 'SHIP_QUEUE_CEILING_SECONDS': '2'})
        self.assertEqual(result.returncode, 4, result.stdout + result.stderr)
        self.assertIn('still enqueued', result.stdout)

    def test_ceiling_holds_with_a_zero_poll_delay(self):
        self.counting_gh(100000)
        result = self.run_ship('Content guards\tpass\t5s\tu\n', view='OPEN ready-to-merge',
                               extra={'SHIP_QUEUE_CEILING_SECONDS': '5'})
        self.assertEqual(result.returncode, 4, result.stdout + result.stderr)
        self.assertIn('still enqueued', result.stdout)

    def test_ceiling_applies_when_the_queue_read_fails_after_enqueue(self):
        script = self.dir / 'gh'
        script.write_text(script.read_text().replace('cat "$state/ejections"', 'n=$(cat "$state/n" 2>/dev/null || echo 0); echo $((n+1)) > "$state/n"; [ "$n" = 0 ] && echo QUEUED || true'))
        result = self.run_ship('Content guards\tpass\t5s\tu\n', view='OPEN ready-to-merge',
                               extra={'SHIP_QUEUE_CEILING_SECONDS': '5', 'SHIP_QUEUE_POLLS': '2'})
        self.assertEqual(result.returncode, 4, result.stdout + result.stderr)
        self.assertIn('still enqueued', result.stdout)

    def test_never_polls_faster_than_the_gh_guard_allows(self):
        # The guard refuses the same read more than 3 times in 5 minutes; a 60s poll hits that on the fifth call.
        fake_bin = self.dir / 'bin'
        fake_bin.mkdir()
        sleep = fake_bin / 'sleep'
        sleep.write_text('#!/usr/bin/env bash\necho "$1" >> "$FAKE_GH_DIR/sleeps"\n')
        sleep.chmod(sleep.stat().st_mode | stat.S_IEXEC)
        (self.dir / 'checks').write_text('Content guards\tpass\t5s\tu\n')
        (self.dir / 'view').write_text('MERGED \n')
        env = {**os.environ, 'GH': str(self.dir / 'gh'), 'FAKE_GH_DIR': str(self.dir),
               'PATH': f'{fake_bin}:{os.environ["PATH"]}', 'SHIP_POLL_SECONDS': '60'}
        env.pop('SHIP_MIN_POLL_SECONDS', None)
        result = subprocess.run(['bash', str(SCRIPT), '1'], env=env, capture_output=True, text=True, timeout=60, check=False)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        sleeps = [int(x) for x in (self.dir / 'sleeps').read_text().split()]
        self.assertTrue(sleeps and min(sleeps) >= 100, sleeps)

    def test_reports_a_lost_label(self):
        result = self.run_ship('Content guards\tpass\t5s\tu\n', view='OPEN ')
        self.assertEqual(result.returncode, 3)
        self.assertIn('LABEL LOST', result.stdout)
