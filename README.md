# PadanBank

[![CI](https://github.com/mustarishafiq/padanbank/actions/workflows/ci.yml/badge.svg)](https://github.com/mustarishafiq/padanbank/actions/workflows/ci.yml)

**Find out who paid which invoice.** PadanBank matches incoming bank payments to unpaid invoices, explains every match, and learns from each confirmation.

![PadanBank in use](docs/screenshots/demo.gif)

**Stack:** Laravel 13, PHP 8.3, PostgreSQL 16, Inertia, React 19, TypeScript, Motion, Docker, GitHub Actions. The interface is in Malay.

[The problem](#the-problem), [Screens](#screens), [Run it](#run-it), [Scoring](#how-a-match-is-scored), [Accuracy](#accuracy), [Architecture](#architecture), [Engineering decisions](#engineering-decisions)

## The problem

Someone in accounts opens the bank statement, opens the invoice list, and checks line by line who has paid. The data makes that slow:

| Bank statement says | The invoice says | Why it is hard |
|---|---|---|
| `IBG ALI BIN ABU RM500` | Syarikat Ali Enterprise, RM500 | Paid from a personal account |
| `TRF INV1023 1024 RM1,300` | RM800 and RM500 | One payment, two invoices |
| `TRF FARMASI HARAPAN ENTE` | Farmasi Harapan Enterprise | The bank cut the name off |
| `DUITNOW SITI RM299` | RM300 | Amount is slightly short |

PadanBank sorts each payment into one of three groups, and a person makes the final decision:

- **Certain** (*Pasti*): strong clues, exact amount, no close rival. Can be confirmed in bulk.
- **Needs review** (*Perlu semak*): a likely match, with the reasons shown.
- **No match** (*Tiada padanan*): nothing similar enough. Search and pick invoices by hand.

## Screens

### Dashboard

Money flows from the total into each status, drawn as fine lines like the engraving on a banknote. More money means more lines. Below it: weekly income, invoices billed against collected, the age of unpaid balances, and the customers who owe most. Every chart can be switched to a table, and the whole page filters by month.

![Dashboard](docs/screenshots/dashboard.png)

### Review

One row per payment: the bank line on the left, the suggested invoice on the right, and the score between them. Search by name, invoice or amount, and narrow by month. Bulk confirm only touches the payments that match the current filter.

![Review list](docs/screenshots/review.png)

### Why this match?

Each clue adds points toward the 80 needed to be certain. Here one payment covers two invoices.

![Match details](docs/screenshots/match-desktop.png)

### Pick invoices by hand

Open invoices are listed with the closest balance first. The bar shows how much of the payment is covered. Part payments are allowed, and the rest of the invoice stays open.

![Invoice picker](docs/screenshots/pick-invoice.png)

### Close a small difference

A customer pays RM3,427.81 for an RM3,429.81 invoice because the bank took a fee. Up to RM2.00 can be closed in one tick. Anything larger stays open as debt.

![Close a small balance](docs/screenshots/close-balance.png)

### Set aside money that is not for an invoice

Transfers between own accounts, supplier refunds, interest and deposits leave the queue with a reason and an optional note. They can be brought back at any time.

![Set aside a payment](docs/screenshots/set-aside.png)

### Large payments need two people

Above a limit set by the admin, confirming becomes a request. A second person approves it, or sends it back with a reason. Nobody can approve their own request, admins included. Until then no balance moves, and the invoices are held so another payment cannot use them.

![Approval queue](docs/screenshots/approvals.png)
![Approving a payment](docs/screenshots/approve.png)

| Role | Can do |
|---|---|
| Staff | Upload, review, confirm small payments, request approval for large ones |
| Supervisor (*Penyelia*) | Everything staff can, plus approve, undo and set aside large payments |
| Admin | Everything a supervisor can, plus manage people and the approval limit |

### Phone and tablet

Works from 320px wide. The same dialog is a popup on desktop, a side panel on tablet (landscape included), and a bottom panel on phone that can be dragged down to close.

| Phone dashboard | Phone review | Phone panel |
|---|---|---|
| ![Phone dashboard](docs/screenshots/phone-dashboard.png) | ![Phone review](docs/screenshots/phone-review.png) | ![Phone panel](docs/screenshots/phone-panel.png) |

| Tablet dashboard | Tablet side panel |
|---|---|
| ![Tablet dashboard](docs/screenshots/tablet-dashboard.png) | ![Tablet panel](docs/screenshots/tablet-panel.png) |

<details>
<summary>More screens: upload, learned names, history, people, sign in</summary>

**Upload.** Drag in a CSV and watch its progress. Bad rows are reported by row number.
![Upload](docs/screenshots/upload.png)

**Learned names.** Which payer name belongs to which customer, and how often that was confirmed.
![Learned names](docs/screenshots/names.png)

**History.** Who decided what, and when.
![History](docs/screenshots/history.png)

**People.** Roles, temporary passwords, and the approval limit.
![People](docs/screenshots/team.png)

**Sign in.** The demo accounts appear only in local mode.
![Sign in](docs/screenshots/login.png)
</details>

## Run it

```sh
git clone https://github.com/mustarishafiq/padanbank.git
cd padanbank
docker compose up --build
```

Open http://localhost:8000. Pick a demo account on the sign-in page (password `padanbank`): Aina is staff, Badrul is a supervisor, Citra is the admin. Start as Aina. Then:

1. **Muat naik**: upload `samples/invois-september.csv`, then `samples/bank-september.csv`.
2. **Semakan > Pasti**: confirm all. Some of the remaining payments soon become certain too, because their payer names are now known.
3. Upload the same bank file again. It adds 0 rows.
4. The demo limit is RM4,000, so a few of those payments are now waiting under **Kelulusan**. Sign in as Badrul in another browser and approve one.

All sample companies and people are invented. The Docker setup is for demos: its passwords are public and it uses PHP's built-in server.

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

## Architecture

```mermaid
flowchart LR
    CSV[CSV upload] --> Q[Queue worker]
    Q --> R[CsvReader<br/>validate and fingerprint]
    R --> DB[(PostgreSQL)]
    DB --> E[MatchingEngine<br/>pure PHP]
    E --> S[Suggestions]
    S --> DB
    DB --> UI[React screens]
    UI -->|confirm, reject, undo| L[Ledger<br/>locks and audit log]
    L --> DB
    L -->|new facts| E
```

1. An upload is queued, read, checked and stored. The original file is then deleted, because it holds bank data.
2. The engine collects candidates by invoice number, amount and name, scores them, then assigns from the highest score down. An invoice is never suggested for two payments.
3. Each decision goes through `Ledger`, which updates balances, the learned names and the audit log in one database transaction.
4. The engine runs again, since every decision teaches it something.

## Engineering decisions

- **Money is integer sen.** No floats in any calculation. Unclear input such as `1.300,50` is refused, not guessed.
- **Uploads are idempotent.** Each bank row has a fingerprint with a unique index. Two genuinely identical payments in one file are both kept.
- **Two people can work at once.** Rows are locked in a fixed order (payment, invoices by id, match). The slower person gets a message, not a double payment.
- **The database is the last guard.** Constraints forbid paying more than an invoice's total, confirming two matches for one payment, or approving your own request.
- **An approval checks everything again.** Balances may have changed since the request, so approving runs the same checks as confirming. Roles are read from the database at that moment, not from the session.
- **The engine is pure PHP.** No database access, so it is fast to test and gives the same output for the same input.
- **One modal component, three shapes.** Built on the native `<dialog>`, so focus, Esc and the inert background come from the browser. CSS decides popup, side panel or bottom panel.
- **Exports are safe to open.** Bank descriptions are written by strangers, so they are stored as text and never as Excel formulas.

## Code map

| Path | Purpose |
|---|---|
| `app/Matching` | Matching engine and weights |
| `app/Actions/Ledger.php` | Confirm, approve, reject, undo, manual match |
| `app/Actions/Team.php` | People, roles and the approval limit |
| `app/Actions/RefreshSuggestions.php` | Runs the engine and replaces old suggestions |
| `app/Import`, `app/Jobs` | CSV reading and background processing |
| `app/Demo` | Data generator and benchmark |
| `app/Http/Controllers/DashboardController.php` | Dashboard figures, summed in PostgreSQL |
| `resources/js/charts` | Hand-written SVG charts, each with a table view |
| `resources/js/pages`, `parts` | React screens |

## Tests

```sh
php artisan test
php artisan padan:benchmark
```

63 tests cover matching rules, CSV parsing, money handling, part payments, small write-offs, set-aside payments, approvals, roles, search, undo, stale decisions, dashboard sums and Excel formula injection. One test fails the build if accuracy drops. CI also runs type checks, the frontend build and code style.

Two users claiming the same invoices at the same moment was checked by hand against a running server: 8 rounds, one winner each time, no double payment. The same was done with one person confirming a payment while another set it aside. That check is not part of CI.

## Known limits

- Approval stops mistakes and simple fraud, not a dishonest admin. An admin can raise the limit or create a second account. Both are written to the history.
- A customer paying in several transfers just under the limit is not flagged.
- CSV only, and one company per installation.
- The two lists refresh by polling, not WebSocket.
- `openspout` has an advisory about *reading* crafted files. This app only writes with it. The fixed release needs PHP 8.4.

## Next

- Read Excel files and specific bank formats.
- Try a small machine learning model, and keep it only if it beats the rules on the same benchmark.

## License

[MIT](LICENSE)
