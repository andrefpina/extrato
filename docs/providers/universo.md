# Universo

| | |
|---|---|
| What you get | Every active Universo card account, such as the credit and the debit account |
| Credentials | `UNIVERSO_USERNAME` and `UNIVERSO_PASSWORD`, the ones you use with Universo |
| Code | Every login |
| History | 89 days |

## Login

extrato first sends the username and password to an availability check, then logs in with them. Universo answers with a challenge and sends you a code. If it answers with a session token instead, no code is needed.

extrato keeps the challenge in the pending login, never the password, and asks for the code. It then logs in again, answering the challenge with the code combined with a secret from the challenge. Universo answers with a session token.

A wrong password stops the run with `Universo: the username or password was not accepted.` A wrong code stops it with `Universo: the code was not accepted.` extrato never tries a code twice.

## Maintenance

While Universo is down for maintenance, it answers every request with an HTML page whose title says so, with an error status. extrato recognises that page at any request and stops with `Universo: under maintenance; try again later.` and exit code `1`, rather than reporting a refused password or an HTTP error. Run it again once Universo is back.

## Accounts

extrato lists the subscriptions of the login, keeps the active Universo cards, and reads each card's account number and type. Each account is labelled with its type, as Universo writes it, and the last 4 digits of its number, such as `CREDIT …1234`.

## Movements

- **89 days back at most.** Universo refuses any search that starts 90 or more days ago, however short, with HTTP 423. A search that starts 89 days ago works. So extrato starts no earlier than 89 days ago and warns on standard error, naming the first day it fetched. A range that ends before that gives an empty export, with a warning.
- **Paging.** Universo's search pages its results, but how to ask for the next page isn't known. When a search reports more than one page, extrato splits the range in two and searches each half, down to single days. If a single day still has more than one page, the run fails rather than leave movements out.
- **Dates** are the day Universo gives for the operation, read as a Lisbon date. extrato keeps the movements whose date is in the range.
- **Amounts** come in euros and are rounded to the nearest cent.
- **Settled** is `true` once Universo marks the movement cleared.
- **Description** is the merchant's name, or `Universo` when there is none. **Details** is Universo's transaction group. **ID** is Universo's own.
