<?php

declare(strict_types=1);

/**
 * Reader for the release gate's waiting-writer announcement.
 *
 * A release, attestation or site deploy that waits for the exclusive host gate
 * announces itself in `<lock>.writer-waiting` and in its own
 * `<lock>.writer-waiting.<pid>`. A new test run that finds a live announcement
 * queues behind that writer instead of taking the gate shared, so a steady
 * stream of test runs cannot starve it. The format is described, with the
 * cases every reader must agree on, in
 * scripts/testing/release-gate-writer-announcement.json, whose bytes are
 * identical in the App, Core and Packages repositories.
 *
 * Kept free of Composer dependencies: with-lock.php requires it before an
 * autoloader exists.
 */
const CAPELL_RELEASE_GATE_HELD = 'CAPELL_RELEASE_GATE_HELD';

/** No writer announces a deadline more than 24 hours ahead; one further ahead than this never holds test runs back. */
const CAPELL_RELEASE_WRITER_DEADLINE_HORIZON_SECONDS = 90000;

/**
 * Every announcement file present: the shared one and each writer's own, never a temporary file.
 *
 * @return list<string>
 */
function capellReleaseWriterMarkers(string $lockFile): array
{
    $shared = $lockFile . '.writer-waiting';
    $prefix = basename($shared) . '.';
    $markers = file_exists($shared) ? [$shared] : [];
    $entries = @scandir(dirname($lockFile));

    if ($entries === false) {
        return $markers;
    }

    $own = [];

    foreach ($entries as $entry) {
        if (! str_starts_with($entry, $prefix)) {
            continue;
        }

        $suffix = substr($entry, strlen($prefix));

        // At most ten ASCII digits and nothing after them: `<pid>.tmp` is a writer's temporary file.
        if (preg_match('/\A\d{1,10}\z/', $suffix) === 1) {
            $own[] = dirname($lockFile) . '/' . $entry;
        }
    }

    sort($own, SORT_STRING);

    return [...$markers, ...$own];
}

function capellReleaseWriterAlive(mixed $pid): bool
{
    // A PID beyond the operating system's range would wrap to another process when signalled.
    if (! is_int($pid) || $pid <= 1 || $pid > 0x7FFFFFFF) {
        return false;
    }

    if (function_exists('posix_kill')) {
        if (posix_kill($pid, 0)) {
            return true;
        }

        // EPERM: the process exists but belongs to another user.
        return posix_get_last_error() === 1;
    }

    if (is_dir('/proc/self')) {
        return is_dir('/proc/' . $pid);
    }

    // Liveness cannot be read here, so the writer's own deadline bounds the wait.
    return true;
}

function capellReleaseWriterLive(string $marker, float $now): bool
{
    if (! is_file($marker) || ! is_readable($marker)) {
        return false;
    }

    $contents = @file_get_contents($marker);

    if ($contents === false) {
        return false;
    }

    try {
        $record = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return false;
    }

    // A JSON object only: a non-empty list decodes to an array too.
    if (! is_array($record) || ($record !== [] && array_is_list($record))) {
        return false;
    }

    $deadline = $record['deadline'] ?? null;

    // A JSON number only: PHP and Python read digit strings differently (a trailing NUL, underscores, other
    // scripts' digits), and the only writer writes a number.
    if (! is_int($deadline) && ! is_float($deadline)) {
        return false;
    }

    // 1e999 and an integer too large for a float decode to INF; a finite deadline beyond the furthest a writer
    // announces would still hold test runs back for good.
    $deadline = (float) $deadline;

    return ($record['schema'] ?? null) === 1
        && is_finite($deadline)
        && $now < $deadline
        && $deadline <= $now + CAPELL_RELEASE_WRITER_DEADLINE_HORIZON_SECONDS
        && capellReleaseWriterAlive($record['pid'] ?? null);
}

/** True while any live writer has announced it is waiting and its own deadline has not passed. */
function capellReleaseWriterWaiting(string $lockFile, ?float $now = null): bool
{
    $now ??= microtime(true);

    return array_any(capellReleaseWriterMarkers($lockFile), fn (string $marker): bool => capellReleaseWriterLive($marker, $now));
}
