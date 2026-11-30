<?php

declare(strict_types=1);

return [
    'description' => 'Review registered site administration metrics from the last 30 days.',
    'empty_description' => 'Capell adds site figures here once it has recorded activity to summarise. It does this once a day, shortly after midnight UTC, so a new site usually shows nothing until the day after its first visits or edits. Nothing needs setting up, but the Laravel scheduler must be running on the server.',
    'empty_heading' => 'No site metrics yet',
    'milliseconds' => ':value ms',
    'no_value' => 'No data',
    'title' => 'Site metrics',
    'unnamed' => 'Metric',
];
