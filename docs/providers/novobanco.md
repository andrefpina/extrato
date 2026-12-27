# Novobanco

| | |
|---|---|
| What you get | One account per credit card of the login |
| Credentials | `NOVOBANCO_USERNAME`, the username you log in to Novobanco's website with, and `NOVOBANCO_PASSWORD`, your 6-digit PIN |
| Code | Never: you approve every login in the Novobanco app |
| History | No known limit, but older movements may need a second approval in the app, which extrato doesn't ask for |

## Login

extrato logs in as Novobanco's website does, page by page, from the login page to the approval in the app. It sends each request once. It never follows a redirect: it reads where the redirect goes, and goes there only when that is on Novobanco's host, under `/web/`.

1. extrato opens the login page, then the PIN form.
2. It sends the username and the PIN. The PIN goes encoded the way the website's own page encodes it, with the key that page gives. The website also sends a fingerprint of the browser. extrato sends an ID of its own instead, made from the username alone, so it is the same on every run.
3. It opens the page that asks for the approval, and Novobanco asks for it in the app.
4. extrato writes `Approve the login in the Novobanco app within 90 seconds.` to standard error. It asks Novobanco every 5 seconds whether you have approved, for at most 90 seconds.
5. Once you approve, it confirms the login, as the page does, and keeps the session cookies for the run.

There is no code to type, so a run needs no terminal once both variables are set. It needs one only to ask for a missing username or PIN.

The pending login holds the session cookies of the login under way, the token the approval is polled with, the approval's two addresses and the fields of the approval form. It never holds the PIN, the encoded PIN or the username. The command line never stores it. A program that stores it should keep it as private as a session, because it is enough to finish the login once you approve it.

## When the login stops

The run ends with exit code `1` and one line on standard error:

- **A PIN that isn't 6 digits, or an empty username,** stops the run before anything is sent: `Novobanco: the password must be the 6-digit PIN.` or `Novobanco: the username is empty.`
- **A wrong username or PIN:** `Novobanco: the username or PIN was not accepted.`
- **A login you refuse in the app:** `Novobanco: the login was refused in the app.` An approval that expires or fails says so: `Novobanco: the approval in the app expired.` or `Novobanco: the approval in the app failed.`
- **No answer in 90 seconds:** `Novobanco: the login was not approved in the app within 90 seconds.` Run extrato again for a new approval.
- **A request Novobanco blocks,** answering with its page that says the requested URL was rejected: `Novobanco: the login was blocked at step 3.`, naming the step.
- **A page that changed** in a way extrato doesn't know: `Novobanco: the login changed at step 4.`, naming the step.

The steps are numbered as the code numbers them, from 1 to 9: the five above are split into the requests each one sends.

## Accounts

One account per credit card of the login, in the order Novobanco lists them. Each is labelled `Card` and the last 4 digits of the card's number, such as `Card …1234`, or `Card` alone when the number Novobanco gives doesn't end in 4 digits. When two cards would have the same label, the second is numbered, as in `Card 2 …1234` or `Card 2`, so each label names one card.

Novobanco's ID for a card is opaque, so `--account 1234` finds the card by the last 4 digits of its label.

extrato lists every card, but its code was written from a login that has one. If yours has more and something looks wrong, please [open an issue](https://github.com/andrefpina/extrato/issues), without your movements or card numbers.

## Movements

- **Paging.** Novobanco lists a card's movements by statement, newest first, 20 at a time. Within a page, the movements are grouped by statement and not sorted by date. extrato reads pages until one holds only movements from before the start of the range, or the listing ends, then keeps the movements whose Lisbon date is in the range. A listing that doesn't end within 25 pages, or repeats a page, stops the run.
- **A second approval.** Past some point, Novobanco asks for a second approval in the app before it lists more. extrato doesn't ask for one. It stops there, exports what it read, and warns on standard error:

  ```text
  Warning: Novobanco: movements before 2026-12-10 may be missing, as listing them needs a second approval in the app.
  ```

  The day is the newest day of the last page read, or the last day of the range when that is sooner, as the pages not read may hold movements up to that day. The export still succeeds. When Novobanco asks for the second approval before listing anything, the run stops with `Novobanco: a second approval in the app is needed before any movement is listed.`
- **Dates** are the day Novobanco gives for the movement, read as a Lisbon date.
- **Amounts** come in euros and are read to the exact cent. An amount that isn't whole cents is treated as a changed response, as is a movement in another currency.
- **Description** is the merchant. Novobanco gives a description of fixed width: the merchant in its first 25 characters, then the city and the country. extrato keeps the merchant, or the whole description when it is too short to hold all three, with spaces collapsed. When nothing is left, it is `Novobanco`.
- **Details** is always null. **ID** is Novobanco's number for the movement.
- **Settled** is always `true`. extrato knows of nothing in the listing that marks a movement as pending, so it cannot tell one that is.
