# Adding a provider

A provider is a class that logs in to a card provider's website or app the way your browser does, and reads movements from the same internal web APIs. This page goes from browser traffic to a tested provider. The same steps fix a provider whose site has changed.

You need an account with the provider. Nothing here sends your credentials or your data anywhere except to the provider itself.

## 1. Capture the traffic

1. Open the provider's website in a private window, then open your browser's DevTools on the **Network** tab.
2. Turn on **Preserve log**, so the capture survives the redirects of a login.
3. Log in, type the code if one is asked for, open the card's movements, and change the date range once.
4. Save the capture as a HAR file. In Chrome, choose **Export HAR (with sensitive data)**; if Chrome offers only the sanitized export, first allow HAR files with sensitive data in DevTools' settings. In Firefox, choose **Save All As HAR**. You need the sensitive data: the cookies and the headers that carry tokens are how the login works.

**Keep the HAR private.** It holds your password, your tokens and cookies, your card numbers and your movements. Keep it outside the repository. Never commit it, attach it to an issue or paste it into a chat, including an AI chat. Delete it when you're done.

A `capture:scrub` command is planned for the next milestone. It will strip credentials from a capture and turn it into a flow map that is safe to share. Until then, keep everything from a capture on your machine.

## 2. Map the flow

Read the capture request by request and write down, in your own words:

- **The login.** Which request takes the username, and how the password is sent: as it is, or hashed. What answers with the code, or with a challenge for it, and what the code is checked against. Which token or cookie authorises the requests after the login.
- **What can be kept.** What a pending login needs to hold so that another process can finish it. It must never be the password.
- **The accounts.** How the cards, accounts or contracts are listed, and what labels them.
- **The movements.** How a date range is asked for, and how results are paged. How dates and amounts are written, and in which timezone. What says whether a movement is pending, and whether it has an ID.
- **The limits.** How far back the provider serves, and what it answers when you ask for more.

That summary becomes the provider's docs page, at the level of "what happens", not as a list of endpoints.

## 3. Write synthetic fixtures

Tests never use real responses. Write each fixture by hand, with the same shape as the real response and values you made up: names, card and account numbers, tokens, amounts and dates. Don't copy a real response and edit it, since one missed field is a leak.

- JSON answers go straight into `Http::fake()` in the test, as in [`CetelemProviderTest`](../tests/Feature/Cards/Cetelem/CetelemProviderTest.php).
- HTML pages go in `tests/Fixtures/<provider>/`, as in [`tests/Fixtures/unibanco`](../tests/Fixtures/unibanco).

Every test runs with `Http::preventStrayRequests()`, so a request that isn't faked fails the test instead of reaching the provider. gitleaks scans every commit, in CI and in the pre-commit hook, but it only finds what looks like a secret. Reviewing your fixtures line by line is still your job.

## 4. Write the provider test-first

The provider goes in `app/Cards/Providers/<Name>/` and implements [`Provider`](../app/Cards/Contracts/Provider.php). Services that make the HTTP calls extend [`ProviderClient`](../app/Cards/Providers/ProviderClient.php), which sets the base URL, JSON and timeouts. [architecture.md](architecture.md) explains the contract.

Only a provider whose code policy is `CodePolicy::UntilDeviceRemembered` gets the state folder, as a `FileStateStore`; every other provider gets a `NullStateStore`, which keeps nothing.

Write each test before the code that makes it pass. The existing providers' tests cover these cases where they apply, and a new provider needs them too:

- `info()` gives the right code policy and history limit.
- `login()` returns a `Session`, or a `PendingLogin` that holds neither the password nor the username.
- `completeLogin()` accepts a code, and a pending login restored with `PendingLogin::fromArray()` works too.
- A wrong password throws `LoginFailed`. A wrong code throws `CodeRejected`, and is tried once only.
- `accounts()` labels each account with its number masked to the last 4 digits, using `Account::masked()`.
- `movements()` keeps only movements whose Lisbon date is in the range, and writes amounts as decimal strings, negative for money out. When the provider can't serve the whole range, it sets `unfetchedBefore`.
- An answer in a shape the code doesn't know throws `ProviderResponseChanged`, with a message that names no account number, URL or response body.
- Every parameter that carries a password, code, token or session is marked `#[\SensitiveParameter]`. Every provider's tests check this with reflection, and so does `ProviderRegistryTest` for the contract; copy that test.

Run `composer check` until it passes. It also runs the architecture test, which fails if the provider uses anything from the command line.

## 5. Register it

- Add a factory to the constructor of [`ProviderRegistry`](../app/Cards/ProviderRegistry.php). The order there is the order `extrato providers` lists.
- Add the base URL to [`config/extrato.php`](../config/extrato.php).

The credentials come from `<NAME>_USERNAME` and `<NAME>_PASSWORD`, with the name in upper case. Before you open a pull request, try a real login on your own machine, with your own account.

## 6. Document it

- Add a page in `docs/providers/`, like [the Cetelem page](providers/cetelem.md): what you get, the login in prose, the quirks and the environment variables.
- Add a row to the providers table in the [README](../README.md#providers).
- Add a line under `## [Unreleased]` in the [CHANGELOG](../CHANGELOG.md).

[CONTRIBUTING.md](../CONTRIBUTING.md) has the setup, the commit style and the rule on real data.
