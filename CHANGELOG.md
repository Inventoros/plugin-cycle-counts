# Changelog

All notable changes to this plugin are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the plugin uses [semantic versioning](https://semver.org/).

## [Unreleased]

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
