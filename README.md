# extrato

[![CI](https://github.com/andrefpina/extrato/actions/workflows/ci.yml/badge.svg)](https://github.com/andrefpina/extrato/actions/workflows/ci.yml)

extrato (Portuguese for "statement") exports your card movements from Coverflex, Universo, Cetelem and Novobanco as JSON, CSV, TSV or Markdown. None of these providers has a public API or lets you download a file, so getting your own movements into a spreadsheet or a budgeting app means copying them by hand. extrato logs in the way each provider's website or app does: it calls the same internal web APIs, or for Novobanco reads the same web pages, worked out from browser traffic, with no headless browser. It runs on your machine, as a Docker image or a single PHP file, and your credentials go only to the provider.

## Providers

| Provider | Asks for a code | History | Notes |
|---|---|---|---|
| [Coverflex](docs/providers/coverflex.md) | Until it remembers the device | No known limit | Meal pocket only. Remembers the device only when given a state folder |
| [Universo](docs/providers/universo.md) | Every login | 89 days | Credit and debit accounts |
| [Cetelem](docs/providers/cetelem.md) | Every login, by SMS | No known limit | One account per card contract. Stops with a message when the password has expired |
| [Novobanco](docs/providers/novobanco.md) | Never: approve every login in the app | No known limit | Credit cards. Warns when older movements need a second approval in the app |
| [demo](docs/providers/demo.md) | Every login: type `123456` | 60 days | Synthetic movements, to try extrato without a card |

`extrato providers` prints the same from the code, with the environment variables each provider reads:

```bash tested
extrato providers
```

```text
+-----------+--------------------------------+---------+----------------------------------------+
| Provider  | Needs a code                   | History | Credentials                            |
+-----------+--------------------------------+---------+----------------------------------------+
| demo      | every login                    | 60 days | none                                   |
| coverflex | until the device is remembered | unknown | COVERFLEX_USERNAME, COVERFLEX_PASSWORD |
| universo  | every login                    | 89 days | UNIVERSO_USERNAME, UNIVERSO_PASSWORD   |
| cetelem   | every login                    | unknown | CETELEM_USERNAME, CETELEM_PASSWORD     |
| novobanco | no, approve in the app         | unknown | NOVOBANCO_USERNAME, NOVOBANCO_PASSWORD |
+-----------+--------------------------------+---------+----------------------------------------+
```

## Quick start

Try the demo with Docker. It needs no card and no account:

```bash
docker run --rm -it ghcr.io/andrefpina/extrato export demo --format markdown
```

The demo asks for a code, as a real provider does. Type `123456`. To skip the prompt, add `-e EXTRATO_DEMO_CODE=123456` to the `docker run` command, or set `EXTRATO_DEMO_CODE=123456` in your shell when you use the PHAR. No other provider reads a code from the environment.

```text
 ┌ Code sent to the demo; type 123456 ──────────────────────────┐
 │ ••••••                                                       │
 └──────────────────────────────────────────────────────────────┘

| provider | account | date | description | details | amount | currency | settled | id |
|---|---|---|---|---|---:|---|---|---|
| demo | Demo credit …4321 | 2026-12-07 | Pending: Farmácia | Health | -12.00 | EUR | false | demo-4 |
…
```

The rest of this README writes `extrato` for the command. With Docker, that is `docker run --rm -it ghcr.io/andrefpina/extrato`; with [the PHAR](#without-docker-the-phar), it is `php extrato.phar`. The demo dates its movements from today, so your dates will differ from the ones shown here.

### Real use

Credentials come from the environment variables `<PROVIDER>_USERNAME` and `<PROVIDER>_PASSWORD`. Docker's `-e NAME`, with no value, passes a variable on from your shell:

```bash
docker run --rm -it -e CETELEM_USERNAME -e CETELEM_PASSWORD \
  ghcr.io/andrefpina/extrato export cetelem --from 2026-11-01 --to 2026-11-30
```

When a variable is missing, extrato asks for it, and hides the password as you type. A real provider's code is always typed at a hidden prompt. Novobanco sends no code: extrato asks you, on standard error, to approve the login in the Novobanco app within 90 seconds. There are no `--password` or `--code` options, because other programs on your machine can read a command's arguments. To keep the password out of your shell, see [Keeping credentials safe](#keeping-credentials-safe).

`export` takes these options:

| Option | Meaning |
|---|---|
| `--from=YYYY-MM-DD` | The first day. Default: 30 days before `--to` |
| `--to=YYYY-MM-DD` | The last day. Default: today in Lisbon. Both days are included |
| `--account=…` | Only this card or account: its last 4 digits, or its full label as `accounts` lists it |
| `--format=…` | `json`, `csv`, `tsv` or `markdown`. Default: `csv` |
| `--output=FILE` (or `-o FILE`) | Write to this file instead of standard output |
| `--locale=…` | Write numbers as this locale does, such as `pt-PT`. See [Numbers for your locale](#numbers-for-your-locale) |
| `--state-dir=DIR` | Keep the Coverflex device token here. See [Remembering Coverflex](#remembering-coverflex) |

`accounts` lists the cards or accounts a login can see, with numbers masked to their last 4 digits:

```bash tested
extrato accounts demo
```

```text
Demo credit …4321
Demo debit …8765
```

Standard output carries only data: the movements, or the accounts. Prompts, warnings and errors go to standard error. The exit code is `0` on success, `1` when the provider or the login fails, and `2` for bad usage, such as an unknown provider or a bad date. Each command has `--help`, with examples.

### Saving to a file with Docker

Under `docker run -t`, Docker sends standard error to standard output and adds a carriage return to every line end. A `> file.csv` would then catch the prompts and warnings too. Use `-o` (`--output`) with a mounted folder instead:

```bash
docker run --rm -it -e CETELEM_USERNAME -e CETELEM_PASSWORD \
  -v "$PWD:/out" --user "$(id -u):$(id -g)" \
  ghcr.io/andrefpina/extrato export cetelem --from 2026-11-01 --to 2026-11-30 -o /out/november.csv
```

`--user` runs the container as you. Without it, the container runs as uid 10001, which on Linux can't write to your folder, and extrato stops before it logs in, naming the folder.

## Formats

Every format has the same columns, in the same order: `provider, account, date, description, details, amount, currency, settled, id`. [docs/output-format.md](docs/output-format.md) describes each one, and [docs/movement.schema.json](docs/movement.schema.json) is the JSON Schema. The demo's movements include a comma, quotes, a `|`, a tab and a line break, to show how each format copes.

### JSON

For programs: an array of objects, with amounts as strings so that nothing rounds them.

```bash tested
extrato export demo --format json --account 8765
```

```json
[
    {
        "provider": "demo",
        "account": "Demo debit …8765",
        "date": "2026-12-02",
        "description": "Transferência recebida",
        "details": "Ref:\tsalary\nDecember",
        "amount": "1500.00",
        "currency": "EUR",
        "settled": true,
        "id": "demo-5"
    }
]
```

### CSV

The default. RFC 4180, with a header row, commas, a point as the decimal mark and CRLF line ends.

```bash tested
extrato export demo --format csv
```

```text
provider,account,date,description,details,amount,currency,settled,id
demo,"Demo credit …4321",2026-12-07,"Pending: Farmácia",Health,-12.00,EUR,false,demo-4
demo,"Demo credit …4321",2026-12-06,"Café Central",Restaurants,-3.40,EUR,true,demo-1
demo,"Demo credit …4321",2026-12-04,"Livraria ""Bertrand"", Lisboa",,-24.90,EUR,true,demo-2
demo,"Demo credit …4321",2026-11-27,"Supermercado | Loja 12",Groceries,-1234.56,EUR,true,demo-3
demo,"Demo debit …8765",2026-12-02,"Transferência recebida","Ref:	salary
December",1500.00,EUR,true,demo-5
```

### TSV

Tab-separated. A tab or line break inside a field becomes a space.

```bash tested
extrato export demo --format tsv
```

```text
provider	account	date	description	details	amount	currency	settled	id
demo	Demo credit …4321	2026-12-07	Pending: Farmácia	Health	-12.00	EUR	false	demo-4
demo	Demo credit …4321	2026-12-06	Café Central	Restaurants	-3.40	EUR	true	demo-1
demo	Demo credit …4321	2026-12-04	Livraria "Bertrand", Lisboa		-24.90	EUR	true	demo-2
demo	Demo credit …4321	2026-11-27	Supermercado | Loja 12	Groceries	-1234.56	EUR	true	demo-3
demo	Demo debit …8765	2026-12-02	Transferência recebida	Ref: salary December	1500.00	EUR	true	demo-5
```

### Markdown

A table to paste into notes or an issue. A `|` inside a field is escaped.

```bash tested
extrato export demo --format markdown
```

| provider | account | date | description | details | amount | currency | settled | id |
|---|---|---|---|---|---:|---|---|---|
| demo | Demo credit …4321 | 2026-12-07 | Pending: Farmácia | Health | -12.00 | EUR | false | demo-4 |
| demo | Demo credit …4321 | 2026-12-06 | Café Central | Restaurants | -3.40 | EUR | true | demo-1 |
| demo | Demo credit …4321 | 2026-12-04 | Livraria "Bertrand", Lisboa |  | -24.90 | EUR | true | demo-2 |
| demo | Demo credit …4321 | 2026-11-27 | Supermercado \| Loja 12 | Groceries | -1234.56 | EUR | true | demo-3 |
| demo | Demo debit …8765 | 2026-12-02 | Transferência recebida | Ref:	salary December | 1500.00 | EUR | true | demo-5 |

## Numbers for your locale

By default, amounts are written with a point, as in `-1234.56`, which is what programs expect. With `--locale`, or the `EXTRATO_LOCALE` environment variable, CSV, TSV and Markdown write amounts with that locale's decimal mark. The option wins over the variable. Any locale that PHP's `intl` extension knows works.

When the decimal mark is a comma, CSV also switches its separator to `;`, as Excel expects in Portugal and most of Europe. With any locale, CSV starts with a UTF-8 byte order mark, so that Excel shows accented letters correctly.

```bash tested
extrato export demo --format csv --locale pt-PT
```

```text
provider;account;date;description;details;amount;currency;settled;id
demo;"Demo credit …4321";2026-12-07;"Pending: Farmácia";Health;-12,00;EUR;false;demo-4
demo;"Demo credit …4321";2026-12-06;"Café Central";Restaurants;-3,40;EUR;true;demo-1
demo;"Demo credit …4321";2026-12-04;"Livraria ""Bertrand"", Lisboa";;-24,90;EUR;true;demo-2
demo;"Demo credit …4321";2026-11-27;"Supermercado | Loja 12";Groceries;-1234,56;EUR;true;demo-3
demo;"Demo debit …8765";2026-12-02;"Transferência recebida";"Ref:	salary
December";1500,00;EUR;true;demo-5
```

Dates stay `YYYY-MM-DD` and column names stay in English, so the file still works in scripts. JSON ignores the locale. extrato never reads your system locale (`LANG`), so a command gives the same file on any machine.

## Keeping credentials safe

Typing your password at the prompt is safe, but you have to do it every time. Setting it with `export` in your shell leaves it in the shell's memory, and maybe in its history. A password manager's command-line tool can instead give it to one command only.

With [1Password](https://developer.1password.com/docs/cli/), keep secret references in a file such as `extrato.env`. It holds no secrets, only where to find them:

```text
CETELEM_USERNAME=op://Personal/Cetelem/username
CETELEM_PASSWORD=op://Personal/Cetelem/password
```

`op run` needs a signed-in 1Password CLI session. It reads the secrets, sets the variables for this one command, and Docker passes them on:

```bash
op run --env-file=extrato.env -- docker run --rm -it -e CETELEM_USERNAME -e CETELEM_PASSWORD \
  ghcr.io/andrefpina/extrato export cetelem --from 2026-11-01 --format json
```

With [Bitwarden Secrets Manager](https://bitwarden.com/help/secrets-manager-cli/), name the secrets `CETELEM_USERNAME` and `CETELEM_PASSWORD`. `bws run` sets a variable for each secret, named after it. It also needs your access token, in `BWS_ACCESS_TOKEN` or with `--access-token`:

```bash
bws run -- docker run --rm -it -e CETELEM_USERNAME -e CETELEM_PASSWORD \
  ghcr.io/andrefpina/extrato export cetelem --from 2026-11-01 --format json
```

## Remembering Coverflex

Coverflex asks for a code until it remembers your device. After a code, extrato asks Coverflex to remember it, and Coverflex answers with a device token. extrato keeps that token only when you give it a folder, with `--state-dir` or `EXTRATO_STATE_DIR`. Without one it keeps nothing, and Coverflex asks for a code on every run.

```bash
mkdir -p -m 700 ~/.config/extrato
docker run --rm -it -e COVERFLEX_USERNAME -e COVERFLEX_PASSWORD \
  -v ~/.config/extrato:/state -e EXTRATO_STATE_DIR=/state \
  ghcr.io/andrefpina/extrato export coverflex
```

On Linux, the folder must be writable by uid 10001, the image's user. Either give it to that user with `sudo chown 10001 ~/.config/extrato`, or add `--user "$(id -u):$(id -g)"` to run the container as you. When extrato can't write to the folder, it warns before it logs in that it can't remember the device there, naming the folder, and goes on without keeping a new token. It still reads a token already in the folder, but only when the user it runs as can read the folder, as with a `:ro` mount used with `--user`; otherwise every run asks for a code.

The token is written to `coverflex.user_agent_token`, readable by its owner only (`0600`). When extrato creates the folder, it makes it `0700`. Delete the file to make extrato forget the device.

## Without Docker: the PHAR

Each [release](https://github.com/andrefpina/extrato/releases) has `extrato.phar`, a single file that runs with PHP 8.4 and its `intl` extension:

```bash
curl -LO https://github.com/andrefpina/extrato/releases/latest/download/extrato.phar
php extrato.phar export demo
```

Standard output and standard error stay apart with the PHAR, so `php extrato.phar export cetelem > november.csv` works as you would expect.

## Safety

- **It runs on your machine.** There is no extrato server. extrato talks only to the provider you name.
- **Your credentials go only to the provider.** They come from the environment or a hidden prompt and stay in memory. They are never written to disk, never taken as command-line arguments, and never printed in an error. With extrato's own `-v` (verbose, given after the image name, not Docker's `-v` for volumes), an unexpected error shows a stack trace with files and function names, never function arguments.
- **It stores nothing but the opt-in Coverflex token,** and only in the folder you give it.
- **Export files are written `0600`,** readable by you only, when extrato writes them with `--output`. It writes to a temporary file and renames it once the export has succeeded, so a failed export leaves an existing file as it was.
- **It's for your own data only.** Use it with your own accounts and credentials.
- **It's not affiliated with any provider.** Coverflex, Universo, Cetelem and Novobanco have not made, checked or approved it. Their names belong to their owners.

[SECURITY.md](SECURITY.md) says what extrato protects against, what it doesn't, and how to report a vulnerability.

## When it breaks

extrato uses the providers' internal APIs and web pages, and providers change their sites without notice. When one does, extrato stops working for that provider until someone updates it. You will see a one-line error such as `Coverflex: the login answered without a token.` or `Universo answered HTTP 500.`

To report it or fix it, see [Contributing](#contributing). [docs/adding-a-provider.md](docs/adding-a-provider.md) shows how to look at a provider's traffic safely and test a fix against synthetic data. A fix depends on someone with an account at that provider having the time.

## How it's built

- [docs/architecture.md](docs/architecture.md): the core is separate from the command line, and a test enforces it. The two-step login can be finished in another process.
- [docs/output-format.md](docs/output-format.md): every column, the format rules and the locale rules.
- [docs/adding-a-provider.md](docs/adding-a-provider.md): from browser traffic to a tested provider.
- One page per provider: [Coverflex](docs/providers/coverflex.md), [Universo](docs/providers/universo.md), [Cetelem](docs/providers/cetelem.md), [Novobanco](docs/providers/novobanco.md) and [the demo](docs/providers/demo.md).
- [CONTRIBUTING.md](CONTRIBUTING.md), [SECURITY.md](SECURITY.md) and [CHANGELOG.md](CHANGELOG.md).

extrato is written in PHP 8.4 with Laravel Zero. The tests never reach the network, and every fixture is made up. CI runs Pint, Larastan at its highest level, the Pest suite (which also runs this README's examples), a build of the Docker image, a secret scan and a link check. The provider code comes from the author's own earlier private tool.

## Contributing

Contributions are welcome, and the most useful one is a fix after a provider changes its site.

To report a bug, open an issue with the command you ran, the error message and what `extrato --version` prints, but never your credentials or your movements. Report a vulnerability privately, as [SECURITY.md](SECURITY.md) says, not in a public issue.

To change the code, fork the repository, make a branch and open a pull request. [CONTRIBUTING.md](CONTRIBUTING.md) covers the setup, the commit style and the rules, such as no real data and tests first. Before you push, run:

```bash
composer install
composer check
```

To add a provider, follow [docs/adding-a-provider.md](docs/adding-a-provider.md).

## License

[MIT](LICENSE).
