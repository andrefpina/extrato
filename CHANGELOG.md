# Changelog

All notable changes to extrato are listed here. The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and extrato follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- Coverflex: exports include new movements again. The list extrato read stopped showing new movements in mid-December 2026, though Coverflex still answered, so exports silently missed every movement since. extrato now reads Coverflex's operations, as Coverflex's web app does.
- Coverflex: **the IDs change.** Coverflex gives its operations IDs of their own, which differ from the IDs earlier versions of extrato exported for the same movements. If you deduplicate on the `id` column, movements you have already exported will come back as new. To catch up, start the next export with `--from` the date of the last Coverflex movement you have, and remove the movements of that day you already had.
- Coverflex: when Coverflex says it has more operations than it sent, the run stops with an error such as `Coverflex: the operations answer lists 2 of its 3 operations.`, instead of exporting part of the range.

### Changed

- Coverflex: `details` is Coverflex's category, such as `meals`, or null for a top-up. It was the subcategory, such as `meal`.
- Coverflex: a top-up of the meal pocket is described as `Carregamento de alimentação`, and any other movement without a merchant as `Coverflex`.
- Coverflex: rejected movements are left out, as cancelled ones already were.

## [0.2.0] - 2026-12-08

### Removed

- The Unibanco provider, because Unibanco cards have moved to Novobanco.

## [0.1.0] - 2026-12-07

The first release.

### Added

- `export`: the movements of a date range as JSON, CSV, TSV or Markdown, to standard output or to a file with `--output` (or `-o`). Options for the range (`--from`, `--to`, both days included, in Lisbon time), one card or account (`--account`) and the format (`--format`, CSV by default).
- `accounts`: the cards or accounts a login can see, for use with `--account`.
- `providers`: each provider, when it asks for a code, how far back it goes and the environment variables it reads.
- Providers: Coverflex (meal pocket), Universo (89 days of history), Cetelem (stops with a message when the password has expired) and Unibanco (no code; read from HTML). Also a demo provider, with a public code, to try extrato without a card.
- Credentials from `<PROVIDER>_USERNAME` and `<PROVIDER>_PASSWORD`, or a prompt that hides the password. Codes are typed at a hidden prompt; only the demo also reads `EXTRATO_DEMO_CODE`.
- Coverflex remembers the device between runs, only with `--state-dir` or `EXTRATO_STATE_DIR`.
- `--locale` and `EXTRATO_LOCALE`: amounts with the locale's decimal mark in CSV, TSV and Markdown. For Excel, CSV then starts with a byte order mark, and is separated by `;` when the mark is a comma.
- Files written with `--output` are `0600`, written through a temporary file and a rename.
- Account numbers masked to their last 4 digits in every output.
- Exit codes: `0` on success, `1` when the provider or the login fails, `2` for bad usage.
- One-line error messages that never show a response body or a credential. `-v` adds a stack trace without arguments for unexpected errors.
- A JSON Schema for the JSON output, in `docs/movement.schema.json`.
- A Docker image, `ghcr.io/andrefpina/extrato`, for amd64 and arm64, running as uid 10001. A PHAR, `extrato.phar`, attached to each GitHub release. Both are built from `v*` tags.
- CI: Pint, Larastan at level max, Pest (including the README's examples), the Docker image with the demo run in it, a gitleaks secret scan and a Markdown link check. A gitleaks pre-commit hook.
- Documentation: the README, the output format, the architecture, adding a provider, a page per provider, CONTRIBUTING and SECURITY.

[Unreleased]: https://github.com/andrefpina/extrato/compare/v0.2.0...HEAD
[0.2.0]: https://github.com/andrefpina/extrato/releases/tag/v0.2.0
[0.1.0]: https://github.com/andrefpina/extrato/releases/tag/v0.1.0
