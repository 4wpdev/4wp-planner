# 4wp-planner — Architecture

Internal planning instrument. **Planning only — no automated actions.**

## Domain model

```
4wp-planner
├── Projects      Workspaces (4wp.dev, client, …)
├── Plans         Time-bound planning periods (weekly / monthly / quarterly)
├── Items         Atomic work units (article, release, social post, …)
└── Insights      Internal gap analysis and reminders
```

**Calendar (week / month)** is a **view** over Plans and Items — not a product module name.

## Entity relationships

```
Project 1 ── * Plan 1 ── * Item *
```

- **Project** — long-lived workspace.
- **Plan** — scoped planning window inside a project (`start_date` → `end_date`, period type).
- **Item** — belongs to a **Project** (required) and optionally a **Plan**.
- **Insight** — computed rule output (not stored); reads Items + Plans.

## Layers

| Layer | Responsibility | MVP |
|-------|----------------|-----|
| Projects | CRUD workspaces | ✓ |
| Plans | Weekly / monthly / quarterly plans | ✓ |
| Items | Typed tasks with status, due date, platforms | ✓ |
| Insights | Overdue, gaps, overload rules | ✓ |

## Views (UI, not domain)

| View | Where | Purpose |
|------|-------|---------|
| Dashboard | Overview | Stats + quick add |
| List | Items, Plans | Tables / kanban |
| Week | Plans | FullCalendar `timeGridWeek` |
| Month | Plans | FullCalendar `dayGridMonth` |

## Swimlanes

One screen per `fwpp_product` term. Time goes down, the site (source) is the first lane, platforms and SEO are read-only lanes next to it. A row = a material on the day it appeared on the site, or its repost on a later day. Details are in tooltips: hover shows, a click pins; cards of materials have one fixed size.

- Order of the list: term meta `_fwpp_menu_order` (drag and drop or arrow keys on the handle). Without a place: last, by name. With a type filter the visible ones are shuffled between their own places.
- Term type (`_fwpp_type`): `product` (default) / `course` / `series` / `group`.
- A record belongs to a product by the product tag: the private `fwpp_product` term on the record itself. Also by term meta: `_fwpp_sl_main`, `_fwpp_sl_terms` (`taxonomy:slug`), modules of its courses, minus `_fwpp_sl_exclude` (hidden). Terms with the slug of the product are always added automatically, minus those turned off in `_fwpp_sl_skip_terms`.
- Campaign: `Campaigns/<swimlane slug>/campaign.json` in publish-hub adds the tabs Plan, Materials, Clusters, Top 10 Goals (`Campaign`, `Campaign_Screen`). The file holds only the plan; statuses come from the records, positions from 4WP SEO Helper. No file, no tabs.
- Platforms of planned materials: `platforms` in `campaign.json` (`{"post": [...], "video": [...]}`, or a list on one material) draws "Planned" dots on the timeline. View only: 4WP Social is not touched.
- Plan dates (`Campaign_Dates`, POST `fwpp/v1/campaign/date`): one change updates the post date, `campaign.json`, `planned_at` in `meta.json` and `Date:` in the article. Development only (hub on disk, `FWPP_GAPS_FILE`); elsewhere the plan is read-only.
- New material (`Campaign_Create`, POST `fwpp/v1/campaign/material`): folder with a stub and `meta.json` in the hub, a draft through the import of 4WP Drive, a line in `campaign.json`. Author, category and links are taken from a material of the same query. A failed step removes what was made.
- The swimlane is view only. Materials are added on the "Add product" form and the product edit screen (hidden only on the latter) or by the tag in the "4WP Planner" box of a record (`Swimlane_Fields`).
- Promoted page: post meta `_fwpp_promotes` = `default` or platform key => record id. Drawn as a solid line from a publication to the page, on hover. Not set: the video's `source_url` (4WP Social).
- `Products::records( $term )` is the only source of "records of a term" (Swimlanes, Products, Overview).
- Send to index: buttons of the row (all engines that are on) and of the card (one engine) call `forwp-seo/v1/index-submit` of 4WP SEO Helper; `manage_options`, published records only. The helper sends from production only.
- Focus keyword position: a check of Positions if the site was found, otherwise Search Console for this phrase and this page (longest period), otherwise no data.
- State is never stored: platforms from 4WP Social `Status_Index`, index and keywords from 4WP SEO Helper, enrolments from LMS4WP. All optional.
- TODO: agents from the server logs, backlinks (Ahrefs, Google Search Console).

## REST API (`fwpp/v1`)


- `/projects`, `/projects/{id}`
- `/plans`, `/plans/{id}` — fields: `metric`, `target` (T1), `fact` (F1), `highlights` (T3)
- `/plans/{id}/report` — 3T5F: T1–T3, F1–F2 (F3–F5 = null until metric providers)
- `/items`, `/items/{id}` — filters: `project_id`, `plan_id`
- `/products` — GET list, POST create (`name`, `slug`, `type`, `description`, `page_url`, `wporg`, `github`; an existing slug = 409). Ability: `forwp-planner/create-product`
- `/order` — POST `type` (project | plan), `ids`: sets `menu_order`; lists sort by it
- `/swimlanes/search?q=&kind=record|term`
- `/swimlanes/{id}/import` — POST `key` (`course|doc|post:<id>`): import one hub material of the swimlane and publish it by its date; `update:<post>` — a published record takes the current hub text, its date, status and slug stay
- `/swimlanes/order` — POST `ids` (capability `manage_categories`); the same order on the Products screen
- `/insights`
- `/meta`

## File map

```
includes/
  class-post-types.php      CPT: project, plan, item
  class-plan-meta.php       Plan fields + formatting
  class-item-meta.php       Item fields + formatting
  class-insights.php        Insight rules
  class-social-metrics.php  Goal metrics "Views · <platform>" from 4WP Social daily rows (read-only)
  class-swimlanes.php       Swimlane composition, state, forms
  class-swimlane-seo.php    SEO lanes (read-only)
  class-campaign.php        Campaign of a swimlane from publish-hub
  class-campaign-create.php New material from the plan
  class-campaign-dates.php  Dates of planned materials
  class-campaign-screen.php Campaign tabs
  class-swimlanes-screen.php Swimlane list, board, form
  class-swimlane-import.php Group import from the hub, publishing by date
  class-rest-api.php        REST routes
  class-admin.php           Admin menu + screens
  class-plugin.php          Bootstrap, activation seed
```

## 3T5F (0.4.0)

See `docs/STRATEGY.md`, `docs/THREEFIVE.md`. Metric registry: `Plan_Meta::metrics()` + filter `forwp_planner_metrics`; goal (T1) only on `kind = outcome`. T2 = max F1 among closed plans with same period + metric.

## Roadmap (post-MVP)

- Parent / child Items (article → LinkedIn post)
- Plugin registry linked to GitHub / WP.org
- Plan templates and recurring plans
