# Contributing

Thank you for helping. Most changes to extrato are fixes after a provider changes its site. [docs/adding-a-provider.md](docs/adding-a-provider.md) covers that work, and [docs/architecture.md](docs/architecture.md) explains how the code fits together.

## Setup

You need PHP 8.4 with the `intl` extension, and Composer 2. Then:

```bash
composer install
composer check
```

`composer check` runs the same checks as the first CI job, with no network and no secrets:

- Pint, in test mode, for formatting. `vendor/bin/pint` fixes what it reports.
- Larastan, at level max.
- The Pest suite, which also runs the README's examples.

Run the tool from the checkout with `php extrato`. The demo needs no account:

```bash
EXTRATO_DEMO_CODE=123456 php extrato export demo --format markdown
```

Two slower checks run only when you ask for them:

```bash
EXTRATO_BUILD_TEST=1 vendor/bin/pest --filter=BuildTest   # builds the PHAR and exports the demo with it
docker build -t extrato .                                  # builds the Docker image
```

## The pre-commit hook

The hook scans your staged changes for secrets with [gitleaks](https://github.com/gitleaks/gitleaks), as CI does on every push. Install gitleaks, then turn the hook on once:

```bash
git config core.hooksPath .githooks
```

The commit fails if gitleaks finds something, or if gitleaks isn't installed.

## No real data, ever

Nothing from a real account goes into the repository: no names, card or account numbers, tokens, cookies, amounts or dates from real movements. That includes test fixtures, issues, commit messages and screenshots.

- Write fixtures by hand with made-up values. Don't edit a real response down, because one missed field is a leak.
- Never commit a HAR capture or a saved page, even a "cleaned" one.
- Tests can't reach the network: `Http::preventStrayRequests()` is on for every test.

## Rules the code follows

- Write the test first, and see it fail, before the code that makes it pass.
- The core, `App\Cards`, doesn't use the command line or the output formats. The architecture test fails if it does.
- Credentials and codes never reach disk, a log or an error message. Mark every parameter that carries one `#[\SensitiveParameter]`. There are no `--password` or `--code` options.
- Error messages never include a response body, a URL with an account number, or a credential.
- Account numbers in output and labels are masked to their last 4 digits, written `…1234`.
- Standard output carries only data. Prompts, warnings and errors go to standard error.
- Code, docs and messages are in English.

## Docs

- A code block in the README fenced as `bash tested` must hold only `extrato …` command lines against the demo. The test suite runs each one and expects exit code `0` and some output.
- Links between docs are relative, and CI checks them with lychee. To check them locally: `lychee --offline README.md 'docs/**/*.md'`.
- A change users can see gets a line under `## [Unreleased]` in [CHANGELOG.md](CHANGELOG.md).

## Commits and pull requests

- One logical change per commit, with its tests and docs.
- The subject is a short imperative sentence, with no full stop, such as `Port the Cetelem provider and detect an expired password`. The body, when there is one, says what changed and why.
- A pull request says what it fixes or adds, and how you checked it. For a provider fix, say what changed on the provider's side, but never paste a real response.
- `composer check` passes before you push.

## Security issues

Don't open a public issue for a vulnerability. [SECURITY.md](SECURITY.md) says how to report one privately.
