# Unibanco

| | |
|---|---|
| What you get | One card: the one Unibanco's client area selects |
| Credentials | `UNIBANCO_USERNAME` and `UNIBANCO_PASSWORD` |
| Code | Never |
| History | No known limit |

Unibanco is the one provider here with no JSON API to read. extrato reads its homebanking's HTML pages, as a browser would show them.

## Login

Unibanco's login goes through a Microsoft Azure AD B2C sign-in page. extrato does what a browser does, with a browser's user agent and its own cookie jar:

1. It opens the homebanking's home page and finds the link to the sign-in page.
2. It opens the sign-in page and reads the settings the page's form needs.
3. It sends the username and password to the sign-in page.
4. It confirms the sign-in, which answers with a redirect that carries an ID token.
5. It hands the ID token to the homebanking site, which sets the session cookies and sends it to the client area.

No code is asked for. The cookies live in memory for the run only, so every run logs in from scratch.

If any step answers in a way extrato doesn't expect, it stops with `Unibanco: the login flow changed at step N.`, where N is the step above. That tells whoever fixes it where to look. If Unibanco asks for an SMS code at the home page, extrato stops at step 1 too, because it has no way to answer it. A wrong username or password stops with `Unibanco: the username or password was not accepted.`

## Movements

- **One card.** extrato reads the card the client area has selected, labelled `Unibanco card`. If your login has more than one card, only that one is exported.
- **One search** for the whole range: the site doesn't page its results. extrato reads each movement from the hidden fields in the results page, and keeps only those dated in the range. A page with no movements must still have the marker of a results page; without it, extrato treats the site as changed.
- **No IDs.** Unibanco's pages give movements no ID, so `id` is always null. Two equal purchases on the same day are two rows, and extrato keeps both.
- **Amounts** are the credit minus the debit, both in cents.
- **Settled** is `true` once Unibanco marks the movement firm.
- **Description** is Unibanco's description, with spaces collapsed. **Details** is always null.
