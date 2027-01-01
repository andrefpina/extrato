# Output format

Every format has the same nine columns, in this order:

`provider, account, date, description, details, amount, currency, settled, id`

The [JSON Schema](movement.schema.json) describes the JSON output, and the test suite validates the demo's JSON against it.

## Columns

| Column | JSON type | Meaning |
|---|---|---|
| `provider` | string | The provider's name, as `extrato providers` lists it: `coverflex`, `universo`, `cetelem`, `novobanco` or `demo`. |
| `account` | string | The label of the card or account, as `extrato accounts` lists it. Any number in it is masked to its last 4 digits, as in `…1234`. |
| `date` | string, `YYYY-MM-DD` | The day the provider shows for the movement, in Lisbon time. |
| `description` | string | Who the movement was with, such as the merchant. |
| `details` | string or null | The provider's extra text about the movement, such as a category. Null when it has none. |
| `amount` | string | A decimal number with two decimals, such as `-12.34`. Negative means money out. |
| `currency` | string | The ISO 4217 code. Always `EUR` today. |
| `settled` | boolean | `false` for a movement that is pending or only authorised. |
| `id` | string or null | The provider's own ID for the movement. Null when the provider has none. |

`amount` is a string, not a number, so a JSON reader can't turn it into a binary floating-point number and lose a cent.

Movements come account by account, in the order `extrato accounts` lists the accounts. Within an account, they keep the order the provider gave them. If a provider lists two identical movements, extrato keeps both. A program that imports the file should not drop rows as duplicates.

### What each provider puts in each column

| Provider | `account` | `description` | `details` | `settled` | `id` |
|---|---|---|---|---|---|
| Coverflex | `Meal` | The merchant, else `Carregamento de alimentação` for a top-up, or `Coverflex` | The category, such as `meals`, or null | `true` once Coverflex confirms it | Coverflex's ID for the operation |
| Universo | The account type and its last 4 digits, such as `CREDIT …1234` | The merchant, else `Universo` | The transaction group | `true` once the movement has cleared | Universo's ID |
| Cetelem | The card's name and the contract's last 4 digits | The movement's label, without its "Utilização…:" prefix | The payment type | `true` once Cetelem has posted the movement; `false` for a card hold | Cetelem's ID, which a hold doesn't keep once it is posted |
| Novobanco | `Card` and the card's last 4 digits, such as `Card …1234`, numbered when two cards would share it | The merchant, from the first 25 characters of a fixed-width description, else the whole description, else `Novobanco` | Always null | Always `true` | Novobanco's movement number |
| demo | `Demo credit …4321` or `Demo debit …8765` | Made up | Made up, or null | `false` for one movement | `demo-1` to `demo-6` |

The provider pages say more about where these come from: [Coverflex](providers/coverflex.md), [Universo](providers/universo.md), [Cetelem](providers/cetelem.md), [Novobanco](providers/novobanco.md) and [the demo](providers/demo.md).

## Formats

### JSON

- A pretty-printed array of objects, one per movement, with a line break at the end.
- Text is UTF-8, written as it is: `"Farmácia"`, not `"Farm\u00e1cia"`.
- A range with no movements gives `[]`.
- JSON ignores `--locale`. It's for programs, so amounts always use a point.

### CSV

- RFC 4180: a header row, then one row per movement, each ending in CRLF.
- Fields are separated by `,`, or by `;` when a locale's decimal mark is a comma (see below).
- A field is quoted when it holds the separator, a quote, a space, a tab or a line break. A quote inside a field is doubled: `"Livraria ""Bertrand"", Lisboa"`.
- A line break inside a field stays in the field, inside its quotes.
- Booleans are written `true` and `false`. Null is an empty field.
- UTF-8, with no byte order mark unless a locale is set.
- A range with no movements gives the header row alone.

### TSV

- A header row, then one row per movement, each ending in LF.
- Fields are separated by a tab and never quoted. A tab, CR or LF inside a field becomes a space, so a field can't split a row.
- Booleans are written `true` and `false`. Null is an empty field.
- A range with no movements gives the header row alone.

### Markdown

- A GitHub-flavoured table, with the `amount` column aligned right.
- A `|` inside a field is escaped as `\|`. A CR or LF inside a field becomes a space, so a field can't break the table.
- Booleans are written `true` and `false`. Null is an empty cell.
- A range with no movements gives the header and the separator row alone.

## Locale

With no locale, amounts are written with a point, as in `-1234.56`, and CSV uses commas. That's the neutral format, for programs.

A locale is set with `--locale`, or with the `EXTRATO_LOCALE` environment variable. The option wins over the variable, and `--locale=` with an empty value turns the variable off. With a locale:

- **Amounts** in CSV, TSV and Markdown use the locale's decimal mark, taken from PHP's `intl` extension. Any locale it knows works, not a fixed list. Thousands separators are never added: `pt-PT` writes `-1234,56`.
- **CSV** switches its separator to `;` when the decimal mark is a comma, as Excel expects in Portugal and most of Europe. It also starts with a UTF-8 byte order mark, with any locale, so that Excel shows accented letters correctly.
- **Dates** stay `YYYY-MM-DD`. Excel reads them in every locale.
- **Column names** stay in English, so the file still works in scripts.
- **JSON** doesn't change.

A locale that `intl` doesn't know is bad usage, with exit code `2`. The system locale (`LANG`, `LC_*`) is never read, so the same command gives the same file on any machine, and inside Docker too.

## Dates and the range

`--from` and `--to` are days in Lisbon time, and both are included. By default, `--to` is today in Lisbon and `--from` is 30 days before it. Each movement is dated by its day in Lisbon, whatever timezone the provider uses.

Universo and the demo have a known limit on how far back they serve. When the range starts before it, extrato exports what the provider has and writes a warning to standard error that names the first day it fetched. The export still succeeds.

Novobanco has no known limit, but asks for a second approval in the app before it lists older movements, and extrato doesn't ask for one. When the listing stops there, extrato exports what it read and warns on standard error that movements before a day may be missing, naming the day. The export still succeeds. [The Novobanco page](providers/novobanco.md#movements) says how the day is chosen.

## Standard output and standard error

Standard output carries only the export. Prompts, warnings and errors go to standard error, so `> file.csv` and pipes get clean output. With `--output`, extrato writes the file and says how many movements it wrote, on standard error.
