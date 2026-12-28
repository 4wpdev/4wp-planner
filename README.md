# 4WP Planner

Internal planning instrument for content, plugins, and releases.

**Planning only — no automated actions.**

See [ARCHITECTURE.md](ARCHITECTURE.md) for the domain model.

## Domain structure

```
4wp-planner
├── Projects      Workspaces (4wp.dev, clients)
├── Plans         Weekly / monthly / quarterly windows
├── Items         Articles, releases, social posts, tasks
└── Insights      Internal gap analysis
```

**Week / month calendar** = view inside **Plans**, not a separate product module.

## Install

1. Activate **4WP Planner** in WP Admin → Plugins
2. Menu: **4WP Planner** → Overview / Swimlanes / Gaps / Publish Plan / Kanban / Settings

Demo data seeds on first activation (project, weekly plan, 3 items).

## Order

Products, Projects and Plans are ordered by dragging rows (or arrow keys on the handle).

## REST API

`fwpp/v1` — `/projects`, `/plans`, `/items`, `/order`, `/insights`, `/meta`

## Version

0.13.0 — Swimlanes: "Import from hub" has a second table, "Update published": live records take the current text, SEO and media of their hub package. Date, status and address stay.

0.12.2 — Swimlanes: lessons under their modules. The button of a module opens its lessons, the button of the course opens all of them. Lessons are not counted in the totals.

0.12.1 — Swimlanes: one button in the board header checks the Google index of every page that is not indexed or not checked yet. Reposts are indented, with their own icon and a small dot.

0.11.2 — Swimlanes: campaign tabs Plan, Materials, Clusters, Top 10 Goals, read from the hub `Campaigns/<swimlane>/campaign.json` (GitHub through 4WP Drive on production). Changing dates and adding materials works only on a local site.

0.11.0 — Drag order for Products, Projects, Plans. Calendars removed (Google sync, ICS feeds, Calendars screen); stored settings dropped once. Overview month: day counter, first chips per group, "Show more". Goal metrics "Views · <platform>" (YouTube, TikTok, Facebook) from 4WP Social daily analytics, one per platform.

0.10.2 — Project form: entities sources hide again when the project type is Goal.

0.10.1 — Entities projects: several sources of any kind (Products, taxonomies, post types) in one project.

0.4.0 — 3T5F MVP on Plans (T1, T2, T3, F1, F2; manual outcome metrics), UI fixes. See docs/STRATEGY.md.

0.2.0 — architecture refactor: Plans entity, Calendars layer, views under Plans.
