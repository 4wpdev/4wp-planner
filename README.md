# 4WP Planner

Internal planning instrument for content, plugins, releases, and calendar-driven workflows.

**Planning only — no automated actions.**

See [ARCHITECTURE.md](ARCHITECTURE.md) for the domain model.

## Domain structure

```
4wp-planner
├── Projects      Workspaces (4wp.dev, clients)
├── Plans         Weekly / monthly / quarterly windows
├── Items         Articles, releases, social posts, tasks
├── Calendars     Google + ICS integrations (not a UI module)
└── Insights      Internal gap analysis
```

**Week / month calendar** = view inside **Plans**, not a separate product module.

## Install

1. Activate **4WP Planner** in WP Admin → Plugins
2. Menu: **4WP Planner** → Overview / Projects / Plans / Items / Insights / Calendars

Demo data seeds on first activation (project, weekly plan, 3 items, 1 calendar connection).

## Calendars (MVP)

- **Calendars** screen — register connections per project
- **ICS feed** — import into Google Calendar (From URL)
- **Per item** — “Add to Google Calendar” when due date is set
- OAuth two-way sync — planned

## REST API

`fwpp/v1` — `/projects`, `/plans`, `/items`, `/calendars`, `/insights`, `/meta`

## Version

0.10.2 — Project form: entities sources hide again when the project type is Goal.

0.10.1 — Entities projects: several sources of any kind (Products, taxonomies, post types) in one project.

0.4.0 — 3T5F MVP on Plans (T1, T2, T3, F1, F2; manual outcome metrics), UI fixes. See docs/STRATEGY.md.

0.2.0 — architecture refactor: Plans entity, Calendars layer, views under Plans.
