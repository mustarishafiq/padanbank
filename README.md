# PadanBank

Matches incoming bank payments to unpaid invoices, and explains every match.

Bank statements are messy: names are cut off, people pay from personal accounts, one transfer covers three invoices. PadanBank scores each possible match, sorts payments into **certain**, **needs review** and **no match**, and learns from every confirmation. A person always makes the final decision.

![Dashboard](docs/ringkasan.png)

| Desktop: popup | Tablet: side panel | Phone: bottom panel |
|---|---|---|
| ![Desktop](docs/desktop.png) | ![Tablet](docs/tablet.png) | ![Phone](docs/telefon.png) |

## Run it

```sh
docker compose up --build
```

Open http://localhost:8000 and sign in (the demo account is filled in). Upload `samples/invois-september.csv`, then `samples/bank-september.csv`. All sample companies and people are invented.

<details>
<summary>Without Docker</summary>

Needs PHP 8.3, Node 22 and PostgreSQL 16.

```sh
createuser padanbank --pwprompt   # password: padanbank
createdb padanbank -O padanbank && createdb padanbank_test -O padanbank
composer install && npm ci && npm run build
cp .env.example .env && php artisan key:generate
php artisan migrate --seed
php artisan serve          # terminal 1
php artisan queue:work     # terminal 2
```
</details>

## How a match is scored

| Clue | Points |
|---|---|
| Invoice number appears in the statement | 50 |
| Bare number that matches one invoice | 25 |
| Amount is exact / within RM2 | 30 / 15 |
| Payer name confirmed before for this customer | 45 |
| Payer name looks similar | up to 25 |
| Date is close to the invoice | up to 5 |
| Paid before the invoice was issued | -15 |

A match is **certain** only with 80+ points, an exact amount, no contradicting clue, and no other candidate within 10 points.

This is a rule-based scorer, not machine learning. For money, each decision must be repeatable and explainable.

## Accuracy

`php artisan padan:benchmark` measures the engine on generated data with known answers: 3,866 payments from random seeds that were not used to choose the weights.

| | Certain | Certain and correct | Needs review | Suggestion correct | No match |
|---|---|---|---|---|---|
| First month | 36.3% | 100% | 35.1% | 96.2% | 28.6% |
| After one month of confirmations | 60.6% | 100% | 21.6% | 93.5% | 17.8% |

**Read this with care.** The data is synthetic and I wrote its generator, so real statements will behave differently. It includes truncated names, typos, short and split payments, duplicate payments and wrong invoice numbers. The second row assumes every first-month confirmation was right.

## Engineering decisions

- **Money is integer sen.** No floats in any calculation. Unclear input such as `1.300,50` is refused, not guessed.
- **Uploads are idempotent.** Each bank row has a fingerprint with a unique index. Two genuinely identical payments in one file are both kept.
- **Two people can work at once.** Rows are locked in a fixed order (payment, invoices by id, match). The slower person gets a message, not a double payment.
- **The database is the last guard.** Constraints forbid paying more than an invoice's total or confirming two matches for one payment.
- **The engine is pure PHP.** No database access, so it is fast to test and gives the same output for the same input.
- **One modal component, three shapes.** Built on the native `<dialog>`, so focus, Esc and the inert background come from the browser. CSS decides popup, side panel or bottom panel.
- **Exports are safe to open.** Bank descriptions are written by strangers, so they are stored as text and never as Excel formulas.

## Code map

| Path | Purpose |
|---|---|
| `app/Matching` | Matching engine and weights |
| `app/Actions/Ledger.php` | Confirm, reject, undo, manual match |
| `app/Actions/RefreshSuggestions.php` | Runs the engine and replaces old suggestions |
| `app/Import`, `app/Jobs` | CSV reading and background processing |
| `app/Demo` | Data generator and benchmark |
| `app/Http/Controllers/DashboardController.php` | Dashboard figures, summed in PostgreSQL |
| `resources/js/charts` | Hand-written SVG charts, each with a table view |
| `resources/js/pages`, `parts` | React screens |

Stack: Laravel 13, Inertia, React, TypeScript, Motion, PostgreSQL. Works from 320px wide, and respects reduced-motion settings.

## Known limits

- CSV only, and one company per installation.
- The two lists refresh by polling, not WebSocket.
- A payment that belongs to no invoice cannot be set aside yet.
- `openspout` has an advisory about *reading* crafted files. This app only writes with it. The fixed release needs PHP 8.4.
