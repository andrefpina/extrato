# Cetelem

| | |
|---|---|
| What you get | One account per card contract |
| Credentials | `CETELEM_USERNAME` (your fiscal number, the NIF) and `CETELEM_PASSWORD` |
| Code | Every login, by SMS |
| History | No known limit |

## Login

extrato logs in as Cetelem's homebanking website does. It asks for the fiscal number, then the hashed password, then sends an SMS code:

1. extrato sends your fiscal number. Cetelem answers with a hash for this login.
2. extrato sends the SHA-256 hash of your password with it, as the website does. Cetelem answers with a new hash.
3. extrato asks Cetelem to send the SMS code, and asks you for it.
4. extrato sends the code with the hash. Cetelem answers with a session token.

The pending login keeps the hash from step 2, never the password or its hash.

A hash serves one attempt only. A wrong code ends the run with `Cetelem: Cetelem did not accept the code.` and exit code `1`. Run extrato again to get a new code. It never tries a hash twice.

## When Cetelem stops the login

- **An expired password.** When the password has expired, Cetelem answers the password step with the code `SEC018`. extrato stops before any SMS is sent, with:

  ```text
  Cetelem: Cetelem says the password has expired. Change it at hb.cetelem.pt, then run again.
  ```

  extrato never changes a password. Change it on Cetelem's website, then run extrato again.
- **A captcha.** When Cetelem asks for a captcha, extrato stops with `Cetelem: a captcha is asked for; log in once at hb.cetelem.pt and retry later.` It can't solve one.
- **A wrong fiscal number or password** stops with `Cetelem: the username or password was not accepted.`

## Accounts

One account per card contract of the login. Each is labelled with the name Cetelem gives the card, or its product name, and the last 4 digits of the contract number.

## Movements

- **Paging.** Cetelem lists a contract's movements newest first, a page at a time. extrato reads pages until one reaches back past the start of the range, then keeps the movements whose Lisbon date is in it.
- **Amounts** come written as Cetelem shows them, such as `-1.234,56€`, and are read into cents. An amount with more than two decimals is treated as a changed response.
- **Description** is the movement's label without its "Utilização…:" prefix, with spaces collapsed. **Details** is the payment type. **ID** is Cetelem's own.
- **Settled** is `true` once Cetelem has posted the movement. A posted movement's ID is 20 digits starting with `20`, as it starts with the day it was posted. A card hold has another kind of ID, and is exported with **settled** `false`. When the hold settles, Cetelem drops it and lists the charge again under a new, posted ID, so a program that imports by ID sees the hold go and a new movement come.
