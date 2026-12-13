<?php

declare(strict_types=1);

/**
 * Prints how many parallel workers a tool may start: the slots this run holds in `heavy`, so a weight-3 preflight
 * runs three workers and not one per core. Reads the slots heavy records for the run (HEAVY_SLOT_OWNER), then
 * HEAVY_WEIGHT, and falls back to 2 outside heavy or when neither is readable.
 */
$default = 2;

$owner = getenv('HEAVY_SLOT_OWNER');
$decoded = is_string($owner) && $owner !== '' ? json_decode($owner, true) : null;
$slots = is_array($decoded) && is_array($decoded['slots'] ?? null) ? count($decoded['slots']) : 0;

$weight = getenv('HEAVY_WEIGHT');
$weight = is_string($weight) && ctype_digit($weight) ? (int) $weight : 0;

echo max(1, $slots > 0 ? $slots : ($weight > 0 ? $weight : $default)), PHP_EOL;
