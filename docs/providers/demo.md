# Demo

| | |
|---|---|
| What you get | Two made-up accounts, `Demo credit …4321` and `Demo debit …8765` |
| Credentials | None |
| Code | Every login: `123456`, shown in the prompt |
| History | 60 days |

The demo lets anyone try extrato without a card. It behaves like a real provider: it asks for a code at every login, has more than one account, has a limit on how far back it goes, and warns when a range reaches past it.

## The code

The prompt says `Code sent to the demo; type 123456`. Any other code ends the run with `Demo: Demo did not accept the code.` and exit code `1`.

Tests, CI and the README examples have no terminal to type in. So the demo, and only the demo, also reads its code from `EXTRATO_DEMO_CODE`:

```bash
EXTRATO_DEMO_CODE=123456 php extrato.phar export demo --format json
```

Its code is public and protects nothing. A real provider's code is only ever typed at the prompt.

## The movements

Six movements, always the same, dated from today so that the default range of 30 days shows five of them:

| Days ago | Account | Description | Amount | Settled |
|---|---|---|---|---|
| 0 | credit | `Pending: Farmácia` | -12.00 | no |
| 1 | credit | `Café Central` | -3.40 | yes |
| 3 | credit | `Livraria "Bertrand", Lisboa` | -24.90 | yes |
| 5 | debit | `Transferência recebida`, details with a tab and a line break | 1500.00 | yes |
| 10 | credit | `Supermercado \| Loja 12` | -1234.56 | yes |
| 40 | debit | `Old movement` | -5.00 | yes |

They hold a comma, quotes, a `|`, a tab, a line break and accented letters, so that each format shows how it copes. The tests compare the demo's export in every format with golden files, and in CSV, TSV and Markdown with `pt-PT` too.

The demo serves 60 days back. Ask for more, as with `--from` 90 days ago, and it warns on standard error that it only serves movements from 60 days ago.
