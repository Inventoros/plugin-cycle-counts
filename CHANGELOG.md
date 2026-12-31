# Changelog

All notable changes to this plugin are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the plugin uses [semantic versioning](https://semver.org/).

## [Unreleased]

### Fixed

- A zero percent tolerance flags every difference, even when a large count makes the displayed percentage round to zero.

## [1.1.2] - 2026-12-28

### Fixed

- Approving a count with differences no longer fails with "Review all variances" when the organization sends stock adjustments to approval (Inventoros 2.6 and later) or when the count runs a stock audit that requires variance approval. The approval is recorded as core's variance review, in the approver's name and together with the completion. Core's rules apply whatever the size of the difference: the approver needs View Stock Audits and Approve Stock Adjustments, and did not count the stock that differs (admins may when the organization allows self-approval). The review page says so when they cannot. Older cores are unchanged.
- When the last counter can no longer reach the warehouse, the count is recorded in core under whoever submitted it instead of under the approver.
- Stock that moves while a count is open is no longer misbooked. On Inventoros 2.6 and later, stock sold or received between counting and approval was undone in the product total, which then disagreed with its bins. On every version, stock that moved between creating the count and counting (or recounting) a line was booked a second time. A line is now measured against what is on record when it is counted, and approval books exactly that difference on top of whatever moved since.
- An approval that would take a product or a bin below zero is refused on every version, says which product when it is the total, and books nothing. A recount after the refusal can be approved.
- On Inventoros versions that audit variants, or a line per bin of a warehouse, a product with several audit lines had its difference booked on each of them. A count of SKUs or of a location now leaves products with variants out and names them in a notice. Counts of nothing else, of draft audits with such products, and of audits with a line per bin, are refused with the products named. Counts of them that are already open can be cancelled but not approved.
- A count of a draft audit that is limited to a warehouse no longer has lines for the same product's bins in other warehouses. Their differences were booked in the audited bin and cut off at zero there, so the product total and its bins disagreed.
- A difference is never cut off at zero any more, on any kind of count: an approval that cannot book all of it is refused and books nothing. A product that is below zero on record and has no difference does not hold the count up.
- Stock found in a bin of a product whose home location had no bin yet was added twice: to the counted bin and to a new bin at the home location.
- On Inventoros 2.1 and later, units found missing from a bin with stock reservations are booked as a physical correction, as core does. Such a count could never be approved, not even after a recount.
- On MySQL, stock that moved at the very moment a line was counted or a count was approved could be missed, so the movement was undone or booked twice.

## [1.1.1] - 2026-10-07

### Fixed

- Members who belong to the organization through a membership rather than as their home organization can be chosen as counters, assigned counts and recounts, added to teams, and named as the acting user by other plugins. Users who are not members are still refused.

## [1.1.0] - 2026-10-05

### Added

- A contract for other plugins (version 1): the `cycle_counts_create_count` filter runs a draft core stock audit as a count with the requested policy (blind, tolerances, recount rules), assignee and due date, optionally restricted to some bins; `cycle_counts_count_results` returns the per-bin lines of a completed count. Advanced Cycle Counts uses it to hand its generated counts to this plugin.
- Counts created from an existing audit (and SKU counts) can be limited to chosen bins (`location_ids`).

## [1.0.2] - 2026-10-05

### Fixed

- The counting pages stayed in English whatever language the user chose: the browser bundle shipped only the English messages. It now ships all 14.
- CI installs the core's dependencies before placing the plugin in `plugins/`, so composer no longer warns about the plugin's classes.

## [1.0.1] - 2026-10-05

### Fixed

- Approving a count no longer books bin differences twice on Inventoros with core's bin-aware stock audit completion (#254). The plugin now settles each counted bin against the bins as they were just before completion, so every core version ends with the same per-bin quantities and bins that add up to the totals.

### Changed

- Pages and actions moved to core's plugin namespace: `/p/cycle-counts/...` with route names `plg.cycle-counts.*`; API route names are `plg.cycle-counts.api.*` (the API URIs are unchanged). Core now refuses plugins whose routes collide with its own `/cycle-counts` pages.
- While a count is open, completing its stock audit from the core stock audit page or the REST API is refused (core's `stock_audit_completing` filter), with a message pointing to Cycle counts.

## [1.0.0] - 2026-10-05

### Added

- Cycle counts built on core stock audits: by location, by SKU across bins, or from a draft audit (such as one a core cycle count schedule generated), with one line per product and bin.
- Assignment to a person or a counting team with a due date, and a My counts queue with overdue counts flagged.
- Blind counts: counters never receive expected quantities on the counting screen, the count sheet or the API.
- Keyboard and scanner first counting screen (scan a bin, scan items, `x12` sets a quantity, Enter saves) that works at phone width.
- Automatic recounts when a count is outside a percentage or value tolerance, an optional second-counter rule, reviewer-requested recounts and recount assignment.
- Review with expected, counted, difference, percentage, value and every round, reason codes for every difference, submission and approval by someone other than the submitter.
- Approval books the differences by completing the core stock audit (core `recount` adjustments) and corrects each counted bin through core's per-location stock service, in one transaction.
- Count history per SKU and bin with variance figures, printable count sheets, settings for tolerances, reason codes and teams.
- REST API for handhelds under `/api/v1/plugins/cycle-counts`.
- Four plugin permissions, each combined with the matching core permission.
- Translations in the 14 languages Inventoros ships.
- Tests inside Inventoros on SQLite, PostgreSQL and MySQL, keyboard-only Playwright tests, CI, packaging and release workflows.
