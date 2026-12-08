<?php

declare(strict_types=1);

return [
    'stats_total' => 'All redirects',
    'stats_total_description' => 'Show every redirect',
    'stats_active' => 'Active',
    'stats_active_description' => 'Redirecting visitors now',
    'stats_inactive' => 'Inactive',
    'stats_inactive_description' => 'Switched off, not redirecting',
    'stats_unused' => 'Never used',
    'stats_unused_description' => 'No visitor has followed these yet',
    'stats_needs_attention' => 'Needs attention',
    'stats_needs_attention_description' => 'Chains or loops found by the last health check',

    'hits_chart_heading' => 'Redirect hits, last 30 days',
    'hits_chart_description' => ':count hit in the last 30 days.|:count hits in the last 30 days.',
    'hits_chart_dataset' => 'Hits',

    'health_filter' => 'Health',
    'health_needs_attention' => 'Needs attention (chain or loop)',
    'health_no_problems' => 'No problems found',

    'open' => 'Open',
    'open_tooltip' => 'Open the old address in a new tab to see where it goes',
    'test' => 'Test',
    'test_tooltip' => 'Request the old address and follow where it redirects',
    'test_selected' => 'Test selected',
    'test_selected_modal_description' => 'Requests each selected redirect from the server and follows up to :hops redirects. At most :limit are tested at a time.',

    'test_result_works' => 'Redirect works',
    'test_result_error_page' => 'Redirect ends on an error page',
    'test_result_not_redirecting' => 'The old address does not redirect',
    'test_result_loop' => 'Redirect loop detected',
    'test_result_too_many_hops' => 'Too many redirects',
    'test_result_blocked' => 'Test refused for this address',
    'test_result_unreachable' => 'The site could not be reached',
    'test_result_no_domain' => "This redirect's site has no domain to test against",

    'test_line_tested' => 'Tested: :url',
    'test_line_status' => 'First response: :status',
    'test_line_location' => 'Redirects to: :location',
    'test_line_final' => 'Ends at: :url (:status)',
    'test_line_final_unknown' => 'Ends at: :url',
    'test_line_hops' => 'Redirects followed: :count',
    'test_line_loop' => 'The redirects lead back to :url, so visitors would never arrive. Change the target of one redirect in the loop.',
    'test_line_too_many_hops' => 'Stopped after :count redirects. Point this redirect straight at the final page.',
    'test_line_blocked' => 'The test may not request :host: it resolves to a private or internal address, or uses a port or scheme that is not allowed. Nothing was sent to it.',
    'test_line_unreachable' => 'No response within :seconds seconds. Check that the site is online and its domain is correct.',
    'test_line_no_domain' => 'Add a domain to the site, then test again.',
    'test_line_not_redirecting' => 'Check that the redirect is active and that no page uses the same address.',

    'test_summary_title' => ':count redirect tested|:count redirects tested',
    'test_summary_works' => ':count works|:count work',
    'test_summary_problems' => ':count needs a look: :urls|:count need a look: :urls',
    'test_summary_skipped' => ':count not tested. Select :limit or fewer to test them all.',
];
