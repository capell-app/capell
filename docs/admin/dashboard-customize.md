# Customise your dashboard

Each person's dashboard starts with the widgets fixed for what they may do:

- An author, who edits pages but does not publish them, sees **My drafts** and **Recent changes**.
- An editor, who may publish, also sees pages waiting for review and **Scheduled publishing**.
- An administrator, who may open Site health, also sees the site health strip.

Everyone can change their own dashboard from the **More actions** menu:

1. **Add widget** lists the widgets you can see that are not on your dashboard, including those packages add. Tick one or more and choose **Add**.
2. **Edit dashboard** opens a panel with two tabs. **Show** lists every widget you can see in groups (Work is open, the rest are closed), each with a tick box and a one-line description; a widget that cannot show yet, such as page rankings before a source is configured, is greyed out with the reason. **Order** lists only the ticked widgets, to drag or move with the arrows, with a **Standard** or **Wide** choice where a widget has one.
3. **Reset to default**, at the foot of the Edit dashboard panel, puts back your role's widgets and clears what you added, hid or resized.

Your choices are saved for you alone. Package widgets stay off until someone adds them.

To switch a widget off for everyone, open **Settings**, find the **Dashboard Filament widgets** section and turn off **Enabled** for it.

Marketing Studio and Extensions also expose dashboard customisation from their own pages when the current user can access settings.

## Widget Limits

Some widgets read a numeric limit that controls how many entries they show or how often they refresh. These are set alongside the dashboard settings above:

| Setting                                 | Default | Purpose                                                                              |
| --------------------------------------- | ------: | ------------------------------------------------------------------------------------ |
| `my_work_queue_limit`                   |    `15` | Number of editor work-queue entries.                                                 |
| `recently_published_limit`              |    `10` | Number of recently published entries.                                                |
| `cache_health_refresh_interval_seconds` |    `60` | Cache health refresh interval.                                                       |
| `ai_orchestrator_spend_window_days`     |    `30` | Lookback window for AI orchestrator spend aggregates when that feature is installed. |

## Related guides

- [Admin Dashboard Widgets](dashboard-widgets.md)
- [Register a dashboard Filament widget](dashboard-widget-development.md)
