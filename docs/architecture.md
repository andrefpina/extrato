# Architecture

extrato is a [Laravel Zero](https://laravel-zero.com) command-line application in PHP 8.4. Its code is in three parts.

| Part | Folder | What it does |
|---|---|---|
| The core, `App\Cards` | [`app/Cards`](../app/Cards) | The providers, the movement model, the two-step login and the state store. It knows nothing about terminals, prompts or file formats. |
| The command line, `App\Commands` | [`app/Commands`](../app/Commands) | The `export`, `accounts` and `providers` commands. They read credentials from the environment or a prompt, drive the core, and turn errors into one-line messages and exit codes. |
| The output formats, `App\Output` | [`app/Output`](../app/Output) | JSON, CSV, TSV and Markdown, and how a locale writes numbers. They turn a list of movements into text and know nothing about where it came from. |

## The rules, and the test that enforces them

[`tests/Unit/ArchTest.php`](../tests/Unit/ArchTest.php) checks these on every run of the test suite:

- **The core doesn't depend on the command line.** `App\Cards` doesn't use `App\Commands`, `App\Output`, Laravel Prompts or anything from Laravel Zero. It may use Laravel's components, such as the HTTP client and `Carbon`.
- **The formats don't depend on the commands.** `App\Output` doesn't use `App\Commands`.
- **The core never logs.** `App\Cards` doesn't use the `Log` facade. There are no logging calls anywhere in the code, so no request, response or credential can reach a log.
- **Providers are reached only through the registry.** Nothing outside `App\Cards` uses a class in `App\Cards\Providers`. The commands ask [`ProviderRegistry`](../app/Cards/ProviderRegistry.php) for a provider by name and get back the `Provider` interface.
- **No debugging calls** such as `dd` or `var_dump` are left in.

The split is there so that the core can serve more than this command line. The author's earlier private tool, which the provider code comes from, could use it, and so could a local web page later. Neither would need to change a provider.

## The provider contract

Every provider implements [`Provider`](../app/Cards/Contracts/Provider.php):

```php
interface Provider
{
    public function info(): ProviderInfo;

    public function login(#[\SensitiveParameter] Credentials $credentials): Session|PendingLogin;

    public function completeLogin(#[\SensitiveParameter] Credentials $credentials, PendingLogin $pending, #[\SensitiveParameter] string $code): Session;

    /** @return list<Account> */
    public function accounts(#[\SensitiveParameter] Session $session): array;

    public function movements(#[\SensitiveParameter] Session $session, Account $account, DateRange $range): MovementBatch;
}
```

- `info()` gives the name, the label, when the provider asks for a code, and how many days back it serves. `extrato providers` prints it. A provider whose every login is approved in its own app, with no code, says `CodePolicy::AppApproval`.
- `login()` returns a `Session` when the provider needs no code, or a `PendingLogin` when it sent one or waits for an approval in its app.
- `completeLogin()` turns a pending login and its code into a `Session`. For a login approved in the app, it waits for the approval instead and ignores the code, which the command line gives as `''`.
- `accounts()` lists the cards, accounts or contracts the login can see. A provider with a single card returns one.
- `movements()` returns a `MovementBatch`: the movements of one account whose Lisbon date is in the range, plus `unfetchedBefore`, the first day the provider could serve when the range reached further back. With `partial` true, `unfetchedBefore` is instead the day before which the provider listed movements only in part, as Novobanco does when listing more needs a second approval in its app. The command turns either into its own warning.

A [`DateRange`](../app/Cards/DateRange.php) is two calendar days in Lisbon, both included. A [`Movement`](../app/Cards/Movement.php) is the nine columns of [the output format](output-format.md). Its amount is a decimal string, built from whole cents so that no float rounds it.

## The two-step login

Most providers send a code at login. The command line drives the login through the contract like this:

```mermaid
sequenceDiagram
    actor User
    participant Export as export command
    participant Provider
    participant Site as Provider's API

    User->>Export: extrato export cetelem
    Export->>Export: credentials from the environment, or a prompt
    Export->>Provider: login(credentials)
    Provider->>Site: username and password
    Site-->>User: SMS code
    Site-->>Provider: what the code will be checked against
    Provider-->>Export: PendingLogin (never the password)
    Export->>User: hidden prompt, on standard error
    User->>Export: code
    Export->>Provider: completeLogin(credentials, pending, code)
    Provider->>Site: the code
    Site-->>Provider: session token
    Provider-->>Export: Session
    Export->>Provider: accounts(session)
    Provider-->>Export: list of Account
    loop each account
        Export->>Provider: movements(session, account, range)
        Provider-->>Export: MovementBatch
    end
    Export->>User: the movements, on standard output
```

When no code is needed, `login()` returns the `Session` at once and the prompt is skipped. Coverflex does this once it remembers the device.

### A login approved in the app

Novobanco sends no code. It asks for every login to be approved in its app, and its `info()` says `CodePolicy::AppApproval`. The contract stays the same:

1. `login()` goes through the login up to the approval, and returns a `PendingLogin`. By then, Novobanco has asked the app for the approval.
2. The command writes `Approve the login in the Novobanco app within 90 seconds.` on standard error, taking the name from `info()`, and calls `completeLogin()` with an empty code at once. It shows no prompt, so it needs a terminal only to ask for a missing credential.
3. `completeLogin()` asks Novobanco every 5 seconds whether the login was approved, for at most 90 seconds from the call, however long ago `login()` was. Once it is approved, it finishes the login and returns the `Session`.

A login refused in the app, an approval that expires or fails, or no answer in 90 seconds is a `LoginNotApproved`.

### Why the pending login can be serialised

[`PendingLogin`](../app/Cards/PendingLogin.php) has `toArray()` and `fromArray()`. Its array holds the provider's name, a few strings of state and, if the provider says, where the code was sent. For Cetelem the state is the hash the code is checked against. For Universo it is the challenge Universo answered with. For Novobanco it is the session cookies of the login under way, as JSON, the token the approval is polled with, the path it is polled at, the address of the approval page and the fields of its form, as JSON. It never holds the password, the username or a hash of the password: the Cetelem, Universo and Novobanco tests check this, and Novobanco's also that it never holds the PIN as encoded for the site. The Coverflex and demo pending logins hold no state at all.

Novobanco's pending login needs more care than the others. Its cookies are those of a session that becomes logged in once the approval comes, so a stored copy is enough to finish the login then, without the PIN. A program that stores one should keep it as private as a session, and delete it once the login is finished or given up. When it is restored, the addresses in it must still be on Novobanco's host, under `/web/`, as during the login, and a state that isn't one `login()` made is a `LogicException`, before any request is sent.

So a login doesn't have to finish in the process that started it. A program that gets the code minutes later, on another request or in another process, can store the pending login, restore it, and call `completeLogin()` when the code arrives. A web page would work this way: one request starts the login, the next one sends the code. The command line finishes the login in the same process, but the contract doesn't assume it.

`completeLogin()` takes the credentials again, because Universo and Coverflex check the code by logging in again with it. The process that finishes the login gets them from its own source.

The `Session` has no array form, and doesn't need one. It holds a token, or Novobanco's cookie jar, and lives only as long as the run. It can also hold warnings, for what went wrong without stopping the login, such as a Coverflex device token that couldn't be kept. The command line writes them on standard error.

## State between runs

[`StateStore`](../app/Cards/Contracts/StateStore.php) is a small key-value interface: `get`, `put` and `forget`. The registry hands one to every provider, and only Coverflex uses it, for its remembered-device token. So the commands give a `FileStateStore` only to a provider that asks for a code until the device is remembered, which is Coverflex, and a `NullStateStore` to every other one, without looking at the folder.

- [`NullStateStore`](../app/Cards/State/NullStateStore.php) keeps nothing. It's the default.
- [`FileStateStore`](../app/Cards/State/FileStateStore.php) keeps one file per key, in the folder given by `--state-dir` or `EXTRATO_STATE_DIR`. It creates a missing folder with mode `0700`. It writes each value to a new temporary file that it creates in that folder and makes `0600` before the value goes in, so neither the umask nor a default ACL on the folder can widen it, then renames it over the old one. The temporary file is always in that folder: when the store can't create it there, it creates none anywhere else. When it can't create its folder or write a value, it throws `StateNotSaved`. A value it can't read counts as none, and it tells a callback, which the commands give it to warn on standard error, naming the key and the folder.

Another program could back the interface with its own cache.

## Errors

The core throws its own exceptions, each with a message written in the code that never holds a credential, a response body or an account number:

- `LoginFailed`: the provider refused the login, usually the username or password. `CodeRejected`, `PasswordExpired` and `LoginNotApproved` extend it.
- `LoginNotApproved`: the login wasn't approved in the provider's app. It was refused there, the approval expired or failed, or no answer came in 90 seconds.
- `ProviderResponseChanged`: the provider answered in a shape extrato doesn't know. This is usually how a site change shows up.
- `ProviderUnderMaintenance`: the provider says it is down for maintenance, as Universo does with its maintenance page. It isn't a `LoginFailed`: the same login should work later.
- `UnknownProvider`: no provider has that name.
- `StateNotSaved`: the state store couldn't create its folder or write a value. Its message names the folder, never the value. The commands catch it when the folder can't be created, and Coverflex when a value can't be written, because its device token only spares the next run a code: the run goes on, with a warning that the device can't be, or wasn't, remembered.

The commands turn every error into one line on standard error. They print the message of the exceptions above, and of their own `MissingInput`. For an HTTP error they print only the status, as in `Universo answered HTTP 500.`, because Laravel's `RequestException` message includes the response body. When the provider can't be reached, they print `Could not reach <provider>.` (such as `Could not reach Cetelem.`) instead of the connection error, whose message holds the URL. For anything else they print only the exception's class. Under `-v`, an unexpected error also prints its trace, with each frame's file, line and function, but never its arguments. Every string parameter that carries a password, a code or a token is marked `#[\SensitiveParameter]`, so PHP hides it in its own traces too. Novobanco also marks every parameter that carries its session, its pending login or its cookie jar. PHP never prints an object's contents in a trace, so a `Credentials` or `Session` argument is safe there as well.

| Exit code | When |
|---|---|
| `0` | Success, including an export with no movements |
| `1` | The provider or the login failed, a credential or a code is needed and there is no terminal, or the `--output` file can't be written |
| `2` | Bad usage: a missing provider, an unknown provider, option, format or locale, a bad date, `--from` after `--to`, an `--output` folder that doesn't exist or can't be written to, or `--account` matching no account or more than one |

## The command line

- [`LogsIn`](../app/Commands/Concerns/LogsIn.php) is the login above. It reads `<PROVIDER>_USERNAME` and `<PROVIDER>_PASSWORD`, prompts for what's missing, and asks for the code at a hidden prompt, or, for a login approved in the app, asks on standard error for the approval. Laravel Prompts writes to standard error, so standard output carries only data. Only the demo also reads a code from `EXTRATO_DEMO_CODE`.
- [`SummarisesErrors`](../app/Commands/Concerns/SummarisesErrors.php) is the one-line summary above.
- [`ExportCommand`](../app/Commands/ExportCommand.php) checks usage before it logs in or creates a folder. That includes the folder it will write `--output` to, which must exist and be writable, so a bad mount stops the run before a code is typed. A state folder it can't create or write to doesn't stop the run: for Coverflex, a warning before login says that the device can't be remembered there, and a token already in it is still read, but only when the user extrato runs as can read the folder; otherwise every run asks for a code. It writes `--output` to a temporary file in the same folder, made `0600` before anything goes in, so neither the umask nor a default ACL on the folder can widen it, and renames it over the target only once everything has succeeded.

## Adding a provider

A provider is a class in `app/Cards/Providers/<Name>/` that implements `Provider`, plus a line in the `ProviderRegistry` constructor and its base URL in [`config/extrato.php`](../config/extrato.php). [adding-a-provider.md](adding-a-provider.md) walks through it.

## Tests

- Every test runs with `Http::preventStrayRequests()`, so a request that isn't faked fails the test. Provider tests use `Http::fake` with made-up responses.
- Golden files in `tests/Fixtures/golden/` hold the demo's export in every format, and in CSV, TSV and Markdown with `pt-PT`, byte for byte.
- The demo's JSON is validated against [`movement.schema.json`](movement.schema.json).
- Process tests run `php extrato` as a user would, with no terminal, and check standard output, standard error and the exit code.
- [`ReadmeExamplesTest`](../tests/Feature/ReadmeExamplesTest.php) runs every example in the README marked `bash tested`.
- `BuildTest` builds the PHAR and exports the demo with it. It's slow, so it runs only with `EXTRATO_BUILD_TEST=1`.

## Distribution

- The [`Dockerfile`](../Dockerfile) builds the PHAR in one stage, then copies it into a PHP 8.4 Alpine image with `intl` and all of ICU's locale data. The image runs as a user with uid 10001, not root.
- The [release workflow](../.github/workflows/release.yml) runs on a `v*` tag. It publishes the image to `ghcr.io/andrefpina/extrato` for amd64 and arm64, tagged with the version and `latest`, and attaches `extrato.phar` to the GitHub release.
- The [CI workflow](../.github/workflows/ci.yml) runs on every push: Pint, Larastan at level max and Pest; a build of the image with the demo run in it; a gitleaks secret scan; and lychee over the Markdown links.
