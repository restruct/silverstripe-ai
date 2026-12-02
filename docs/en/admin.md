# CMS section

`Restruct\AI\Admin\AIAdmin` adds a section **AI** to the CMS (URL segment `ai`, icon `font-icon-chart-line`) with
two tabs:

| Tab | Model | Who sees the rows |
|---|---|---|
| AI calls | `AIUsageLog`: the usage log, read-only, with a monthly summary above it | `AI_VIEW_USAGE` ("View AI usage and cost") |
| AI prompts | `AIPrompt`: the prompts, editable (see [Prompts](prompts.md)) | `AI_EDIT_PROMPTS` ("Edit AI prompts") |

Both permissions are in the permission category "AI".

**Usage tab.** The monthly summary shows, per month and feature for the last 12 months: calls, errors, refused
calls, input and output tokens, cache reads and writes, the models used, the estimated cost in euros, the cap (with
its cap group, when shared) and whether it was reached. The summary is shown only to holders of `AI_VIEW_USAGE`.
Below it is the raw log, searchable on feature, model and status. Rows cannot be created, edited, deleted or
imported: importing rows would forge cost history.

## Access

A member may open the section when they hold `CMS_ACCESS_LeftAndMain` or ANY of the codes in
`AIAdmin.view_permission_codes` (default `AI_VIEW_USAGE`, `AI_EDIT_PROMPTS`); ADMIN always may. Each tab is listed
for everyone who can open the section, and its rows check their own permission, so a member with only one of the
permissions sees the other tab empty.

`required_permission_codes` is `AI_VIEW_USAGE`: that is the code the CMS menu and permission UI show for the
section. (`LeftAndMain` requires ALL codes in that setting, so it cannot express "either permission"; `canView()`
does that.)

## Adding a tab from another module

`managed_models` is a list, so a module appends its own model in YAML, and adds the permission that should open the
section for it:

```yaml
---
Name: mymodule-ai-tab
---
Restruct\AI\Admin\AIAdmin:
  managed_models:
    - App\Model\AIReviewItem
  view_permission_codes:
    - APP_VIEW_AI_REVIEW
```

The new tab comes after the base tabs, so the section still opens on the usage tab.

Keep such a tab a real managed model. Do not hide a tab by overriding `getManagedModels()`: `ModelAdmin::init()`
then throws "Invalid Model class" (a 500) for that tab's URL, and a web application firewall that guards admin URLs
can treat that as a scanner probe and ban the member's IP. Restrict the rows instead, with the model's
`canView()`.

To move or rename the section, set `url_segment`, `menu_title` and `menu_icon_class` on `AIAdmin`.

## Date filters

`Restruct\AI\Admin\DayEndFilter` is a search filter for "up to and including this date" on a datetime column: a bare
date (what a date field submits) is compared up to 23:59:59 of that day, so the chosen day's own rows are not left
out. Use it in a model's search context (`getDefaultSearchContext()`) as the "to" half of a date range, next to a
`GreaterThanOrEqualFilter` for "from".
