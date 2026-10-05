# Changelog

All notable changes to this plugin are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the plugin uses [semantic versioning](https://semver.org/).

## [Unreleased]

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
