<?php

declare(strict_types=1);

return [
    'heading' => 'Slow pages',
    'description' => 'Slower than :visitor s for visitors or :admin s in the admin, in the last 7 days. Copies that Cloudflare or stored files answer are not counted.',
    'found' => ':count page was slow in the last 7 days. The slowest: :page, :seconds s.|:count pages were slow in the last 7 days. The slowest: :page, :seconds s.',
    'found_remediation' => 'The list below says what probably makes each one slow and what to do.',
    'show' => 'See the slow pages',
    'more' => 'The :shown slowest of :count are shown.',
    'mark_fixed' => 'Mark as fixed',
    'mark_fixed_label' => 'Mark as fixed: hide :page until it is slow again',
    'marked_fixed' => ':page is hidden until it is slow again.',
    'for_developers' => 'Details for developers',
    'summary' => ':usual s, once|Usually :usual s, at worst :worst s, :count times',
    'list_of' => 'The list of :many',
    'create_of' => 'Adding: :one',
    'edit_of' => 'Editing: :one',
    'update_of' => 'Saving or another action on “:page”',
    'component' => 'A part of a page that updates itself (:name)',
    'not_found' => 'Addresses that do not exist',
    'without_page' => 'Answers without a page, such as sending visitors on to another address',
    // Why it is slow and what to do, in one line.
    'reasons' => [
        'repeated_query' => 'The same database query runs :repeats times. Ask your developer to run it once.',
        'database' => 'Most of the time goes to the database. Ask your developer to look for a missing index.',
        'many_queries' => 'It needs :queries database queries. Ask your developer to load it with fewer.',
        'building' => 'Putting the page together takes the time. Ask your developer whether it waits for another service.',
        'sets_cookie' => 'It sets a cookie, so no copy can be stored. Ask your developer whether it needs the cookie.',
        'marked_private' => 'It is marked as private, so no copy can be stored. Ask your developer whether it has to be.',
    ],
    'not_stored' => [
        'sets_cookie' => 'Its answer sets a cookie, so it is built again for every visit.',
        'marked_private' => 'It is marked as private, so it is built again for every visit.',
        'signed_in' => 'Somebody was signed in at the last slow visit.',
        'question' => 'A search, a filter or a page number was in the address at the last slow visit.',
    ],
    'details' => [
        'route' => 'Name',
        'address' => 'Address',
        'database' => 'Database',
        'database_share' => ':database s of :usual s, :queries database queries',
        'repeated' => 'Most repeated query',
        'memory' => 'Memory at worst',
        'not_stored' => 'Why no stored copy answered',
    ],
    'mail' => [
        'subject' => ':count slow page on :site|:count slow pages on :site',
        'intro' => 'This page became slow in the last 7 days, or slower than before:|These pages became slow in the last 7 days, or slower than before:',
        'more' => 'There is :count more in Site health.|There are :count more in Site health.',
        'button' => 'Open Site health',
        'footer' => 'You get this message at most once a week. You can switch it off in your user account, under Notification preferences.',
    ],
];
