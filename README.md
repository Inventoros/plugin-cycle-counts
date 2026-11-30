# Basic Cycle Counts for Inventoros

**Count stock, review differences and approve adjustments.** An Inventoros Official plugin (free, AGPL-3.0-or-later).

Create a cycle count for selected locations or SKUs and scan the stock you find. Compare expected quantities with actual counts to see where your records differ from the warehouse.

Review discrepancies, approve the count and make inventory adjustments. Keep count history so your team can refer back to earlier results.

![Reviewing a count: expected against counted, recounts and reason codes](docs/screenshots/review.png)

## Contents

- [What it adds to Inventoros](#what-it-adds-to-inventoros)
- [Features](#features)
- [Screenshots](#screenshots)
- [Install](#install)
- [Configure](#configure)
- [How a count works](#how-a-count-works)
- [Permissions](#permissions)
- [How it changes inventory](#how-it-changes-inventory)
- [For other plugins](#for-other-plugins)
- [Compatibility](#compatibility)
- [Develop and test](#develop-and-test)
- [FAQ](#faq)

## What it adds to Inventoros

Inventoros already has stock audits (create, start, count, complete with adjustments), scheduled cycle counts and approvals. This plugin does not replace any of that: **every count it makes is a core stock audit**, and the differences are booked by completing that audit. It adds the operator layer around it:

| Core stock audits | Basic Cycle Counts adds |
|-------------------|-------------------------|
| One count per product | One line per product **and bin**, so a count says which shelf was wrong |
| Anyone with the audit permission counts | Assignment to a person or a team, a due date and a **My counts** queue |
| Counters see the system quantity | **Blind counts**: counters never receive expected quantities |
| A count is a count | **Recounts** when a count is outside a tolerance (percent or value), by a **second counter** |
| Complete books the differences | **Review** with reason codes, then **approval** by someone else, then completion |
| Audit list | **Count history** per SKU and bin with variance figures, and **printable count sheets** |

Deciding what to count and when (ABC classes, risk-based scheduling) and accuracy analytics are part of the separate Advanced Cycle Counts plugin.

## Features

- **Count sheets by location or SKU**: everything in one bin, chosen SKUs in every bin that holds them, or a draft stock audit (for example one a core cycle count schedule generated), counted bin by bin.
- **Assignment**: to a person or a counting team, with a due date. **My counts** lists what each person can count now, soonest due first, overdue counts flagged.
- **Blind counts** (on by default): the counting screen, the count sheet and the API never carry an expected quantity or any stock figure that gives it away.
- **Scan to count**, keyboard and scanner first: scan a bin label, then items (each scan adds one), `x12` sets a quantity, Enter saves. Works at phone width and with keyboard-wedge scanners.
- **Recount workflow**: a count further from the expected quantity than the tolerance percentage, or worth more than the value threshold, is counted again; optionally only by someone who has not counted that line. A recount that repeats the first count confirms it.
- **Review**: expected against counted per bin, the difference, its percentage and value, every round and who counted it. Every difference needs a reason code before the count goes to approval; reviewers can ask for more recounts.
- **Approval**: someone other than the submitter approves (core's admin self-approval setting applies), with the core permission to complete stock audits. Rejecting sends the count back to review with a note.
- **Count history** per SKU and per bin: how often the count matched the records, net and average differences.
- **Printable count sheets** in walking order, blind when the count is blind.
- **REST API** for handhelds: My counts, a count's lines and count entry, with Sanctum tokens.
- Translations in the 14 languages Inventoros ships.

## Screenshots

| | |
|---|---|
| ![My counts](docs/screenshots/my-counts.png) | ![Counting a bin by scan](docs/screenshots/count.png) |
| ![Waiting for approval](docs/screenshots/approval.png) | ![Count history](docs/screenshots/history.png) |
| ![Printable count sheet](docs/screenshots/count-sheet.png) | ![New count](docs/screenshots/new-count.png) |

On a phone: [My counts](docs/screenshots/my-counts-mobile.png), [counting](docs/screenshots/count-mobile.png). Also the [settings](docs/screenshots/settings.png) page.

## Install

From a release: download `cycle-counts-X.Y.Z.zip` from the [releases](../../releases), upload it in **Plugins**, then activate it. Or install it from **Plugins > Marketplace** once it is listed.

From source:

```bash
cd ui && npm ci && npm run build && cd ..
cp -r . /path/to/inventoros/plugins/cycle-counts     # the folder name is the slug
php artisan plugin:activate cycle-counts              # from the Inventoros root
```

Activation creates eight tables, all prefixed `plg_cycle_counts_` (counts, lines, entries, recounts, reasons, teams, team members, settings). Deactivation keeps them. Deleting the plugin drops them and removes its permissions from roles and permission sets. Stock audits, stock adjustments and stock levels are core records and stay.

## Configure

Open **Cycle counts > Settings** (managers):

| Setting | Default | Effect |
|---------|---------|--------|
| Recount above (%) | 5 | A count further from the expected quantity than this percentage of it is counted again. 0 recounts every difference. |
| Or above this value | off | A count whose difference is worth more than this (difference times unit cost, the way core values adjustments) is counted again. |
| Recounts per line | 1 | How many recounts before a line goes to review anyway (0 to 5). |
| Second counter | on | A recount must be done by someone who has not counted that line. |
| Blind by default | on | New counts hide expected quantities from counters. |

Each count copies these when it is created, and the form lets a manager change them per count. The same page edits the **reason codes** (eight defaults are created on first use) and the **counting teams**.

## How a count works

1. **Create** (manager): choose a bin, SKUs or a draft stock audit, an assignee and a due date. The plugin creates the core stock audit, starts it (core takes the system quantities now) and makes one line per product and bin with the bin's quantity as the expected quantity. When a line is counted or recounted, its expected quantity becomes what is on record at that moment, so stock that moved in the meantime is not mistaken for a difference.
2. **Count** (counter): from **My counts**, open the counting screen. Scan the bin label, scan items, press Enter. Lines outside the tolerance go back for a recount; with the second-counter rule they appear in other counters' queues. Counting never touches stock or the core audit.
3. **Review** (reviewer): when every line is counted the count moves to review. Give each difference a reason, ask for recounts where needed, then submit for approval.
4. **Approve** (approver, not the submitter): approving books the differences (see below). Rejecting sends the count back to review with a note.

A count assigned to a person can only be counted by them (or a manager); one assigned to a team by its members; an unassigned one by any counter. A recount can be handed to a particular person from the review page.

## Permissions

The plugin registers four permissions. Each needs the core permission listed next to it as well, so the plugin never grants more than core does. Admins hold them all.

| Plugin permission | Lets a user | Core permission also needed |
|-------------------|-------------|-----------------------------|
| `cycle-counts.count` | See My counts, count, print count sheets | none |
| `cycle-counts.review` | See expected and counted quantities, request recounts, give reasons, submit, see history | none |
| `cycle-counts.approve` | Approve or reject a submitted count | `manage_stock_audits` (and `view_stock_audits` with `approve_stock_adjustments` when core asks for a variance review, see [below](#how-it-changes-inventory); before Inventoros 2.6, `approve_stock_adjustments` when the organization requires approval for adjustments of that size) |
| `cycle-counts.manage` | Create, assign and cancel counts, edit settings, reasons and teams; count anything | `create_stock_audits` |

Warehouse restrictions apply everywhere: a count at a location is visible only to users who may access that location's warehouse. A SKU count spans every bin, so, like the core stock audit behind it, it is for users with access to all warehouses.

Blind counts are only as blind as the counter's other permissions: give counters `cycle-counts.count` without the core stock audit, product and stock permissions that show quantities elsewhere in Inventoros.

On a core without `register_permission()` every step falls back to `manage_stock_audits`.

## How it changes inventory

Nothing changes stock until a count is approved. Counted quantities stay in the plugin until then, and while a count is open the plugin refuses completing its audit from the core stock audit page or the REST API (core's `stock_audit_completing` filter) with a message pointing to Cycle counts. On cores without that filter an audit completed there books nothing (no counts were written to it) and the plugin closes its count.

On approval, in one database transaction with every product of the count locked:

1. The bin lines are rolled up into the core audit items through `StockAuditService::recordCount()`: per product, core's system quantity plus the bin differences found when the bins were counted (bins not on the count are taken as recorded). Stock that moved since stays moved: what gets booked is the difference, whether core measures it against the start of the audit or (since Inventoros 2.6) against the stock on hand.
2. The core audit is completed through `StockAuditService::complete()`. Core books one `recount` stock adjustment per product that differs, referencing the audit, through `StockAdjustment::adjust()`, so the ledger, webhooks and the audit page are exactly as for a core audit. When the organization sends stock adjustments to approval (since Inventoros 2.6), or the audit itself requires variance approval, core wants every difference reviewed first. The approval is that review: it is recorded through `StockAuditReviewService::decide()` in the approver's name, under core's rules (the approver holds `view_stock_audits` and `approve_stock_adjustments` and did not count the stock that differs, unless an admin whose organization allows self-approval).
3. Each counted bin is brought to its counted quantity through core's `ProductLocationStockService::applyDelta()`, measured against the bins as they were just before completion. Core versions differ in what completion does to bins (since Inventoros#254 a location audit books into the audited bin and an organization-wide one drains shortfalls in fulfilment order), so the plugin corrects only what core did not already do: the result is the same per-bin quantities on every core, and no difference is booked twice. Stock found in the wrong bin moves the bins without changing the total.

If stock left after it was counted, so that its difference would take the bin or the product total below zero, approval is refused and nothing at all is booked; send the count back and recount. A second approval (a double click, two approvers at once) finds the count already completed and books nothing. Cancelling a count closes its core audit without booking anything.

## For other plugins

Basic Cycle Counts answers two filters (contract version 1), so a plugin that plans counts can run them through its assignment, blind counting, recounts, review and approval without depending on it. Feature-detect with `has_filter()`; both answer `null` when there is nothing to say.

```php
// Run a draft core stock audit as a count, restricted to some bins (0 = no location).
apply_filters('cycle_counts_create_count', null, [
    'organization_id' => 12, 'actor_id' => 34, 'stock_audit_id' => 56,
    'location_ids' => [7, 8], 'blind' => true, 'tolerance_percent' => 2,
    'tolerance_value' => null, 'require_second_counter' => true, 'max_recounts' => 1,
    'assignee_user_id' => 90, 'due_on' => '2026-10-06', 'name' => 'Aisle A',
]);
// ['contract' => 1, 'count_id' => .., 'stock_audit_id' => 56, 'lines' => 14, 'url' => ..]
// or ['contract' => 1, 'error' => 'forbidden', 'message' => ..]

// The counted lines of a completed count, per bin.
apply_filters('cycle_counts_count_results', null, $organizationId, $stockAuditId);
// ['contract' => 1, 'count_id' => .., 'status' => 'completed', 'lines' => [[product_id, location_id,
//   binned, expected, counted, counter_user_id, counted_at, round, reason_id], ..]]
```

The acting user must belong to the organization and may manage cycle counts; the audit must be a draft of that organization that is not a count yet. Advanced Cycle Counts uses both.

## Compatibility

- On cores with organization memberships (Inventoros#257) members who joined from another organization are included; older cores use the home organization only.
- Inventoros 2.0.0 or newer with the plugin SDK of `main` (plugin permissions, shared components and plugin translations).
- PHP 8.4 or newer. Tested on SQLite, PostgreSQL and MySQL.
- Works with the Barcode Scanning plugin installed or not; the counting screen has its own scan field.
- Routes follow core's plugin namespace: pages and actions under `/p/cycle-counts/...` with route names `plg.cycle-counts.*`, the API under `/api/v1/plugins/cycle-counts` with names `plg.cycle-counts.api.*` (core itself owns `/cycle-counts` for its count schedules).
- SDK gaps, documented rather than worked around in core:
  - Core stock audit items are per product, so a count across several bins of one product cannot tell core which bin each difference belongs to; the plugin settles the bins through `ProductLocationStockService` in the same transaction.
  - There is no page slot on the core stock audit pages, so the plugin links to the audit instead of adding its review there.
  - Completing an open count's audit from the core page is refused through `stock_audit_completing` (Inventoros#254). Older cores have no such filter: there it books nothing and the plugin closes its count.
  - Variants: lines are per product and bin, so on cores that audit variants (Inventoros 2.1 and later) a count of SKUs or of a location leaves products with variants out and says so; a count of nothing else, or of a draft audit that has them, is refused, and so is a warehouse audit with a line per bin of a product. Count those with a stock audit. On older cores audits count products, not variants.

## Develop and test

The tests run inside a real Inventoros:

```bash
git clone https://github.com/Inventoros/Inventoros.git && cd Inventoros
composer install && cp .env.example .env && php artisan key:generate
git clone https://github.com/Inventoros/plugin-cycle-counts.git plugins/cycle-counts
(cd plugins/cycle-counts/ui && npm ci && npm run build)
vendor/bin/phpunit -c plugins/cycle-counts/phpunit.xml
```

Browser tests (keyboard only) need a served core with the plugin active:

```bash
npm ci && npm run build && touch database/database.sqlite && php artisan migrate
php artisan db:seed --class=E2ETestSeeder && php artisan plugin:activate cycle-counts
php artisan serve --port=8000 &
APP_URL=http://127.0.0.1:8000 npx playwright test -c plugins/cycle-counts/e2e/playwright.config.ts
```

`SCREENSHOTS=1` with the same command refreshes the images in `docs/screenshots`.

## FAQ

**Do I still need the core stock audit pages?** For viewing, yes: every count is listed there with its audit number. Count, review and approve plugin counts from the plugin's pages.

**Can I count what a core cycle count schedule generated?** Yes. Choose **A draft stock audit** when creating a count and pick the generated audit.

**What does the counter see on a blind count?** The bin, the SKU, the product name and barcode, and their own counts. Never the expected quantity, another person's count or the difference.

**Why was I not asked to recount my own line?** With the second-counter rule on, a recount goes to someone else.

**Which scanners work?** Any scanner that types the code and sends Enter (keyboard-wedge or HID mode).

**What happens to my data if I remove the plugin?** Assignments, counts, recounts, reasons and teams are deleted. The stock audits and the adjustments their approval booked are core data and stay.

## License

[AGPL-3.0-or-later](LICENSE). See [CONTRIBUTING.md](CONTRIBUTING.md) and [SECURITY.md](SECURITY.md).
