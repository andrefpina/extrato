# Coverflex

| | |
|---|---|
| What you get | The meal pocket only, as one account labelled `Meal` |
| Credentials | `COVERFLEX_USERNAME` (the email you log in with) and `COVERFLEX_PASSWORD` |
| Code | Until Coverflex remembers the device |
| History | No known limit |

## Login

extrato sends your email and password. When Coverflex doesn't know the device, it answers that it has sent you a code, and extrato asks for it. extrato then logs in again with the email, the password and the code.

After a login with a code, extrato asks Coverflex to remember the device. Coverflex answers with a device token, and extrato keeps it only when you have given it a folder with `--state-dir` or `EXTRATO_STATE_DIR`. On the next run, extrato sends the token instead of a code, and Coverflex lets it in without one.

- With no folder, extrato keeps nothing, and every run asks for a code.
- extrato checks before it logs in that it can write to the folder, or create it. If it can't, it warns that it can't remember the device there, naming the folder, and logs in all the same. It still reads a token already in the folder, but only when the user it runs as can read the folder, as with a read-only mount used with `--user`; otherwise every run asks for a code.
- When extrato can't read the token file itself, it warns, naming the file and the folder, and asks for a code.
- If Coverflex refuses to remember the device, the login still works. The next run asks for a code again.
- When extrato can't write the token to the folder after a code, the login still works, with a warning that the device wasn't remembered. The next run asks for a code again.
- When Coverflex no longer accepts a remembered token, extrato expects it to ask for a code, and then the new token replaces the old one. Nobody has seen that happen yet, so it isn't certain. If Coverflex instead refuses the password while a token is kept, delete `coverflex.user_agent_token` from the state folder and run again.

The token is in the file `coverflex.user_agent_token` in that folder, readable by its owner only (`0600`). When extrato creates the folder, it makes it `0700`. Delete the file to make extrato forget the device. With Docker, see [Remembering Coverflex](../../README.md#remembering-coverflex) in the README.

A pending Coverflex login holds no state at all: Coverflex checks the code by logging in again with it.

## Movements

- **Only the meal pocket.** Coverflex has other pockets, and extrato reads only the meal pocket's movements. A login with no meal pocket has no accounts.
- **One request for the whole range.** It isn't known whether Coverflex reads the dates it is asked for in UTC or in Lisbon time. So extrato asks for a day more on each side, then keeps the movements whose Lisbon date is in the range.
- **Left out:** cancelled movements, and Coverflex's own bookkeeping entries for a budget that expires, resets or is removed.
- **Settled** is `true` once Coverflex marks the movement confirmed.
- **Description** is the merchant's name, or Coverflex's description when there is no merchant. **Details** is Coverflex's subcategory. **ID** is Coverflex's own.
- **Amounts** come in cents with a separate debit flag, which gives the sign.
