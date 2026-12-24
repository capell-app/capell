# Work-first dashboard implementation inventory

This inventory maps the requirements in [the approved specification](dashboard-work-first-spec.md)
to the implementation and its verification routes. Current gate results and
outstanding checks are recorded in [Foundation PR #964](https://github.com/capell-app/capell/pull/964)
and [Publishing Studio PR #1885](https://github.com/capell-app/capell-packages/pull/1885).

## Implementation boundaries

- Admin owns the dashboard shell, widget designs, actor preferences, attention
  and analytics contracts. Optional workflow integration uses neutral contracts.
- Publishing Studio supplies assigned work, approvals, workspace readiness,
  meaningful activity and verified publication recovery. Registration checks
  the available Admin capabilities and preserves the older provider fallback.
- Every installation, new or existing, uses this dashboard. The earlier
  dashboard and its `CAPELL_WORK_FIRST_DASHBOARD` switch have been removed.

## Acceptance matrix

These statuses describe the work in this branch, not release approval. Companion
providers and their independent verification are tracked separately by the
coordinating checkout.

| Requirement                                        | Evidence and outstanding work                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| -------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Per-widget switches                                | Focused configuration and provider-call tests cover short/class widget switches, mounted reads and preserved preferences.                                                                                                                                                                                                                                                                                                                                                                                                |
| Role defaults, Add widget and Reset to default     | `RoleDashboardDefaultsTest.php` covers each role's starting widgets, adding a package widget for one person, ignoring a widget that was not offered, and resetting to the role's widgets.                                                                                                                                                                                                                                                                                                                                |
| Personal layouts and scope                         | Order, hide/show, sizes, Save/Cancel, reset, separate site/All-sites storage and remembered scope have focused tests in `WorkFirstLayoutTest.php`, `WorkFirstScopeTest.php` and `AdminWorkspaceTest.php`. `WorkFirstStableRowsTest.php` covers update prompts and removal of unavailable rows. Edit dashboard has a Show tab that groups widgets with a count of what is ticked in each group, and an Order tab that lists only the ticked widgets with keyboard move/resize controls. Native browser checks cover Save/Cancel/restore, keyboard interaction and 390px stacking; shared-runner captures cover the default light/dark layout. |
| Personal work and approvals                        | Native own-draft tests and Publishing Studio assignment/deadline/review tests cover scope and separate direct/shared counts. A real optional-provider browser fixture renders the inherited English approval and opens its comparison page; the fixture retains unrelated installation-health failures.                                                                                                                                                                                                                  |
| Urgent summary, attention, publishing and activity | Purpose-designed widgets separate urgency and improvements, publishing readiness and meaningful activity. Verified recovery persists in bounded actor preferences, rechecks current permissions and contributor access, follows an authorised live UUID replacement, shows a 60-second confirmation and retains an accessible site/timezone history. Optional content status and recently updated widgets remain hidden by default.                                                                                      |
| Analytics                                          | `BuildPageViewsActionTest.php` covers complete coverage, valid zero, disconnected, restricted role, failed fetch and stale cached figures. `VisitorsSnapshotTest.php` covers configured single-site visitor mapping and omits All-sites visitor totals. `BuildCompleteAnalyticsPeriodActionTest.php` covers complete source-local periods across DST. Feature tests exercise scope and stale/failure states; configured external providers require their own source-specific integration acceptance.                     |
| Popular and rising                                 | `PageRankingsTest.php` covers populated and insufficient states, mapping, site selection and thresholds. The default source cannot supply page rankings; configured external providers need separate integration evidence.                                                                                                                                                                                                                                                                                               |
| Accessibility and visual acceptance                | Fresh shared-runner light/dark captures use clean source f74d5d917 and runner d37f411, with zero browser/backend diagnostics. Native browser checks cover populated/empty states, 390px stacking, keyboard chooser/reorder/resize, Save/Cancel/restore and master fallback. The optional fixture proves English approvals and the recovery/history/acknowledgement flow; it recorded one unattributed resource 404 and is diagnostic evidence only.                                                                      |
| Full verification                                  | The guarded local 19-cell matrix passed on fa57ce5b2, and the complete hosted matrix passed on b1ef168dd after recovery integration. Current final-head preflight, coverage and companion results are recorded in the linked PRs. This inventory does not grant release approval.                                                                                                                                                                                                                                        |

No optional integration is claimed merely because an unavailable state renders.

## Ranking capability and thresholds

The built-in daily rollups aggregate page views, searches and clicks by site and language, and the
raw activity bucket retention defaults to one day. They cannot supply reliable
30-day page rankings. The work-first ranking provider therefore defaults to an
unavailable state. Enable `capell-admin.dashboard.work_first.analytics.rankings`
and set its `measure` and `source` labels to match the provider explicitly. Capable integrations must return
authorised managed-page counts for complete comparable periods, excluding utility and error pages.
Rising pages require at least 10 current observations, an absolute increase of
at least 5, and growth of at least 20%. A zero previous count is shown as a new
page only when the provider supplies separate page-creation evidence. Provider-specific integrations must verify their labels, scope, freshness, completeness and browser behaviour against the configured source.

## Audience source mapping

The built-in page-view card uses complete UTC daily Capell activity rollups.
Visitors are omitted until `capell-admin.dashboard.work_first.analytics.visitors`
is explicitly enabled with `measure` and `source` labels matching an installed
`DashboardVisitorsProvider`. The visitor provider is called only for a selected,
authorised site; the All-sites view explains why visitor figures are omitted.
Providers own source-specific complete-period, permission and availability
semantics. The dashboard stores the last successful scoped snapshot without an expiry and
rechecks current access before displaying it as stale after a fetch failure; stale
ranking links are suppressed. Providers supply the actual source-local reporting
dates (inclusive start and exclusive end) with successful or stale figures.
Retention is subject to the configured cache store retaining permanent entries. Contract tests cover this bridge. An installed external provider needs source-specific integration and browser acceptance.

## Configuration keys

## Role defaults

What a person starts with is fixed in code by what they may do, not by a setting:

| Person                               | Starts with                                                             |
| ------------------------------------ | ----------------------------------------------------------------------- |
| Author (may edit, may not publish)   | My drafts and recent changes                                            |
| Editor (may publish pages)           | The author's widgets, plus pages waiting for review and scheduled pages |
| Administrator (may open Site health) | The editor's widgets, plus the site health status strip                 |

Pages waiting for review shows only where a review workflow is installed.
Everything else, including package widgets, page views and the headline figures,
is off until the person picks it from **Add widget** in the dashboard's More
actions menu. **Edit dashboard** shows, orders and resizes what is shown, and
**Reset to default**, in that panel's footer, clears the person's choices so the dashboard goes back to
their role's widgets. Choices are saved per person.

`capell-admin.dashboard.work_first.widgets` is a map of widget keys to booleans.
Setting a key to `false` overrides personal layouts and prevents that widget's
dedicated reads. The built-in keys are `urgent_summary`, `your_work`,
`approvals`, `attention`, `page_views`, `visitors`, `publishing_health`,
`popular_pages`, `rising_pages`, `team_activity`, `content_status` and
`recently_updated`. Unspecified keys default to enabled; a switched-on widget
outside the person's role defaults is offered under **Add widget**. Hiding a widget
personally preserves its preferences and does not disable shared checks needed
by another widget.

`capell-admin.dashboard.work_first.widget_metadata` is keyed by registered widget
class and accepts optional `label`, `description`, `group` and `requirements`
strings. Supported groups are `work`, `content`, `performance`, `system` and
`extensions`; unknown widgets default to `extensions`. For example:

```php
'widget_metadata' => [
    ExampleWidget::class => [
        'label' => 'Example',
        'description' => 'A useful summary.',
        'group' => 'content',
        'requirements' => 'Requires the example provider.',
    ],
],
```

Publishing deadlines, and the dates people choose when they schedule a page to publish
or unpublish, are in the site's time zone. An owner chooses it under **Time zone** on the
site screen. For a site without a choice, `capell-admin.dashboard.work_first.site_timezones`
maps site UUIDs to IANA time zone identifiers; the resolver uses the admin panel's zone
(Filament's, which is the application's unless you set it) when a site has no mapping
either, and UTC for an invalid value. Keep `app.timezone` on `UTC`: dates are stored in that zone without an offset, so
in a zone whose clocks change, a time in the repeated hour is read back as the second one. Built-in daily page-view rollups report
complete UTC days and label them as UTC. Optional source mappings are configured
under `capell-admin.dashboard.work_first.analytics.visitors` and
`capell-admin.dashboard.work_first.analytics.rankings`, each with `enabled`,
`measure` and `source`. Both mappings default off and must match the configured
provider's labels. Unsupported engagement and conversion measures are omitted.

Site and language choices, personal layouts and advisory decisions are stored
per user in the existing `admin_workspace_preferences` JSON column. Recovery observations and history use the same actor-owned storage, bounded to 20 scopes, 100 observations per scope and 50 history records. Site-specific
layouts are shared across individual sites; the All-sites layout is separate.
The dashboard has no site filter of its own: it follows the site chosen in the
header site switcher, and an unreachable site falls back to all the person's
sites. It opens with the lists the person's role starts with; a list with nothing in
it is left out, and when all of them are empty one line points to **New page**,
the header's primary action. Add widget and Edit dashboard sit in the More
actions menu; Reset to default sits in the Edit dashboard panel's footer.

## Guided setup redirect

A site nobody has set up opens guided setup instead of the dashboard, on sign-in too, for
people who may edit it. Set `capell-admin.dashboard.guided_setup.redirect` (environment variable
`CAPELL_GUIDED_SETUP_REDIRECT`) to `false` for provisioned sites that should open on the
dashboard.
