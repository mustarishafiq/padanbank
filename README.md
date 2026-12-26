# PadanBank

[![CI](https://github.com/mustarishafiq/padanbank/actions/workflows/ci.yml/badge.svg)](https://github.com/mustarishafiq/padanbank/actions/workflows/ci.yml)

**Find out who paid which invoice.** PadanBank matches incoming bank payments to unpaid invoices, explains every match, and learns from each confirmation.

![PadanBank in use](docs/screenshots/demo.gif)

[Watch the full demo](docs/demo.mp4) (129 seconds), which also shows a supervisor checking a possible split payment and approving a large one, before an admin changes the rules.

**Stack:** Laravel 13, PHP 8.3 (including the machine learning), PostgreSQL 16, Inertia, React 19, TypeScript, Motion, Docker, GitHub Actions.

[The problem](#the-problem), [Screens](#screens), [Run it](#run-it), [Scoring](#how-a-match-is-scored), [Accuracy](#accuracy), [Machine learning](#does-machine-learning-help), [Many companies](#keeping-companies-apart), [API](#api-and-webhook), [Architecture](#architecture), [Engineering decisions](#engineering-decisions)

## The problem

Someone in accounts opens the bank statement, opens the invoice list, and checks line by line who has paid. The data makes that slow:

| Bank statement says | The invoice says | Why it is hard |
|---|---|---|
| `IBG ALI BIN ABU RM500` | Syarikat Ali Enterprise, RM500 | Paid from a personal account |
| `TRF INV1023 1024 RM1,300` | RM800 and RM500 | One payment, two invoices |
| `TRF FARMASI HARAPAN ENTE` | Farmasi Harapan Enterprise | The bank cut the name off |
| `DUITNOW SITI RM299` | RM300 | Amount is slightly short |

PadanBank sorts each payment into one of three groups, and a person makes the final decision:

- **Certain**: strong clues, exact amount, no close rival. Can be confirmed in bulk.
- **To review**: a likely match, with the reasons shown.
- **No match**: nothing similar enough. Search and pick invoices by hand.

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

### Any bank, any column names

Every bank names its columns differently, so there is no fixed list of supported banks. Known names are read straight away. For anything else, PadanBank guesses, shows what it would read, and asks once. The answer is saved for the next file with the same header row.

![Match the columns](docs/screenshots/columns.png)

### Read PDF statements

Most people get their statement as a PDF, which has words at places on a page and no table. PadanBank rebuilds the table from those places: it finds the column names, sees which amounts line up under which column, and joins descriptions that run over several lines.

It then checks itself. If the statement has a running balance, every payment must explain the step from one balance to the next. When it all agrees, the page says so. When something does not, nothing is added until a person has looked.

![A PDF statement, checked against its balance](docs/screenshots/pdf.png)

A locked PDF asks for its password, uses it once and forgets it. The PDF itself is never stored.

### Remind customers who are late

Overdue invoices per customer, with a message ready in three tones. PadanBank never sends anything itself: a person reads the draft, changes it, opens it in WhatsApp or email, and then marks it as sent. The customer rests for a week before coming back to the list, or until a promised date.

![Reminders](docs/screenshots/reminders.png)
![A reminder ready to send](docs/screenshots/reminder.png)

The hard part is not to chase someone who has paid. So lateness is counted to the last day in the bank statements and not to today, an old statement gives a warning, and an invoice that a waiting payment may settle is left out until that payment is reviewed.

### Close a small difference

A customer pays RM3,427.81 for an RM3,429.81 invoice because the bank took a fee. Up to RM2.00 can be closed in one tick, or another amount the company chooses. Anything larger stays open as debt.

![Close a small balance](docs/screenshots/close-balance.png)

### Set aside money that is not for an invoice

Transfers between own accounts, supplier refunds, interest and deposits leave the queue with a reason and an optional note. Each company keeps its own list of reasons. They can be brought back at any time.

![Set aside a payment](docs/screenshots/set-aside.png)

### Large payments need two people

Above a limit set by the admin, confirming becomes a request. A second person approves it, or sends it back with a reason. Nobody can approve their own request, admins included. Until then no balance moves, and the invoices are held so another payment cannot use them.

![Approval queue](docs/screenshots/approvals.png)
![Approving a payment](docs/screenshots/approve.png)

| Role | Can do |
|---|---|
| Staff | Upload, review, confirm small payments, request approval for large ones |
| Supervisor | Everything staff can, plus approve, undo and set aside large payments |
| Admin | Everything a supervisor can, plus manage people, settings, API keys and the webhook |

### Several payments just under the limit

A limit is easy to walk around: pay RM11,400 as three transfers under RM4,000, and nobody else looks. PadanBank warns when one payer sends payments within 7 days that reach the limit together, and either two of them are within 20% of the limit or several are for the same invoice.

![Possible split payments](docs/screenshots/split.png)

The warning blocks nothing, because there is often a good reason. A supervisor who did not decide any of those payments writes down what they found, and the note is kept in the history. A new payment opens the group again. Setting a part aside, or matching it to another customer, does not hide it.

An admin can also turn on **Require a second person**. Then every part goes through approval like a large payment, until a supervisor has checked the whole group. That check counts as one of the two people, so the checker cannot confirm the parts alone.

### Rules each company sets for itself

The approval limit, how split payments are found, the largest balance that can be closed, the reasons for setting money aside, how many days customers have to pay, and the words of each reminder. Every change is written to the history with the old and the new value.

![Settings](docs/screenshots/settings.png)

### Many companies

One person can work for several companies, with a different role in each. Each card shows how that company's money stands and what is waiting.

![Companies](docs/screenshots/companies.png)

### Connect other systems

Invoices can arrive through an API, and another system is told when one is paid. Every delivery is listed, and a failed one can be sent again.

![Integrations](docs/screenshots/integrations.png)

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

**Upload.** Drag in a CSV, Excel or PDF file and watch its progress. Bad rows are reported by row number, and saved formats are listed.
![Upload](docs/screenshots/upload.png)

**Learned names.** Which payer name belongs to which customer, and how often that was confirmed.
![Learned names](docs/screenshots/names.png)

**History.** Who decided what, and when.
![History](docs/screenshots/history.png)

**People.** Roles and temporary passwords.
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

1. **Upload**: add `samples/invoices-september.csv`, then `samples/bank-september.csv`.
2. **Review > Certain**: confirm all. Some of the remaining payments soon become certain too, because their payer names are now known.
3. Upload the same bank file again. It adds 0 rows.
4. Try a file it has never seen: add `samples/invoices-october.csv`, then `samples/bank-october.xlsx`. Check the suggested columns and save. Then upload `samples/bank-october.csv`, the same statement as CSV. It adds 0 rows. `samples/bank-october.pdf` is the same statement once more, and also adds 0.
5. The demo limit is RM4,000, so a few of those payments are now waiting under **Approvals**. Sign in as Badrul in another browser and approve one. The possible split payments are on the same page. As Citra, open **Settings** and turn on **Require a second person** to make those need approval too.
6. Open **Reminders** to see who is late and write to one of them.
7. Switch to **Butik Seri Laut** at the top left. It already has data, and Badrul is only staff there.

All sample companies and people are invented. The Docker setup is for demos: its passwords are public and it uses PHP's built-in server.

<details>
<summary>Without Docker</summary>

Needs PHP 8.3, Node 22, PostgreSQL 16 and Poppler (`apt install poppler-utils` or `brew install poppler`), which reads the PDF statements.

```sh
psql -U postgres -f docker/db-init.sql      # an ordinary user, not a superuser
createdb -U postgres -O padanbank padanbank_test
composer install && npm ci && npm run build
cp .env.example .env && php artisan key:generate
php artisan migrate --seed
php artisan serve                                  # terminal 1
php artisan queue:work --queue=default,webhooks    # terminal 2
```

The database user must not be a superuser, because PostgreSQL skips row-level security for superusers. The migration refuses to run if it is.
</details>

**Upgrading from an earlier version?** The old Docker setup used a superuser. Run `docker compose down -v` first. This deletes the demo data.

Databases from the earlier Malay version are converted by a migration, but history entries already written stay in Malay.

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

These are rules, not machine learning. For money, each automatic decision must be repeatable and explainable. A small model fills some of the gaps, but it can only suggest.

## Accuracy

`php artisan padan:benchmark` measures the rules on generated data with known answers: 3,866 payments from random seeds that were not used to choose the weights.

| | Certain | Certain and correct | To review | Suggestion correct | No match |
|---|---|---|---|---|---|
| First month | 36.3% | 100% | 35.1% | 96.2% | 28.6% |
| After one month of confirmations | 60.6% | 100% | 21.6% | 93.5% | 17.8% |

**Read this with care.** The data is synthetic and I wrote its generator, so real statements will behave differently. It includes truncated names, typos, short and split payments, duplicate payments and wrong invoice numbers. The second row assumes every first-month confirmation was right.

## Does machine learning help?

A little, and not where I expected. I trained two small models, written in plain PHP, on the same candidates and facts the rules use: a logistic regression and 80 gradient-boosted decision trees.

![Accuracy page](docs/screenshots/accuracy.png)

**For automatic confirmation: no.** 3,866 test payments, first month:

| | Confirmed automatically | Of those, wrong |
|---|---|---|
| Rules, as shipped | 1,402 | 0 |
| Rules, threshold tuned like the models | 2,412 | 0 |
| Decision trees alone | 2,422 | 1 |
| Logistic regression alone | 2,344 | 1 |

Against the shipped rules, the trees look like a huge win. Against rules tuned on the same data, the win disappears. The shipped threshold stays strict because real statements will be messier than my generator.

**When the world changes, a model can be confidently wrong.** In a second test every customer pays the same fee each time, which neither model saw in training. Logistic regression confirmed 384 wrong payments. The rules made 6 mistakes.

**For finding what the rules miss: yes.** So that is the only job the model has. It looks at payments the rules left empty:

| Test data (first month) | Extra correct suggestions | Extra wrong |
|---|---|---|
| Similar to training | 258 | 19 |
| Three times the typos, cut-off names and duplicates | 280 | 18 |
| Same fee every time | 2 | 0 |

- Every model suggestion needs a person. A database constraint stops one from ever being marked certain.
- The logistic model never reached the required 90% on validation data, so it was rejected.
- The model's own confidence runs high: it said 95% where 89% were right. The screen shows the measured rate instead.
- The app counts how often people accept its suggestions, next to the same count for the rules.

![A model suggestion](docs/screenshots/model-suggestion.png)

**How the comparison was kept fair.** Training, choosing thresholds and testing use separate seeds. Nothing was chosen after seeing test results. The tuned-rules row was added after the first test run, to give the rules the same chance. The strongest inputs are gaps between rule scores, so the model builds on the rules and does not replace them. `php artisan padan:train` repeats the whole experiment in about a minute and gives the same model on the same machine.

## Keeping companies apart

The usual way is to add `where company_id = ?` to every query. One forgotten line then shows a customer someone else's money. Here PostgreSQL does the filtering, with row-level security:

1. Each request and each background job sets the current company on its database connection.
2. A policy on every business table only lets that company's rows be read or written. This covers the raw SQL behind the dashboard too.
3. If no company is set, nothing is visible. A mistake shows an empty page, not another company's data.

Three details that are easy to miss:

- **Foreign keys ignore row-level security.** So each key includes the company: a match cannot point to another company's invoice.
- **Superusers ignore it too.** The app connects as an ordinary user, and the migration stops if it does not.
- **Old browser tabs.** If you switch company in one tab, saving from another tab is refused, so an upload cannot land in the wrong company.

An admin cannot reset the password of someone who also works for another company. That would let one company take over an account in the other.

A test reads the PostgreSQL catalog and fails if a table with a `company_id` has no policy. Two tables are listed as exceptions, memberships and API keys, because they are read to find out which company to use. The code filters those itself.

## API and webhook

```sh
curl http://localhost:8000/api/v1/invoices \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" \
  -d '{"invoices":[{"number":"INV-3001","customer":"Kedai Maju","date":"2026-11-02","amount_sen":125000}]}'
```

- **Sending twice is safe.** An invoice number is stored once per company. The answer says `created`, `exists` or `conflict`.
- **No lost or false messages.** The "invoice paid" message is queued in the same database transaction as the decision. If the decision is rolled back, so is the message.
- **Signed and retried.** Each message carries an HMAC signature and a time. Failures are tried 6 times over about two and a half hours.
- **The webhook address is not trusted.** The server opens an address typed by a user, so private networks and redirects are blocked, and the connection is held to the IP that was checked.
- **Keys are shown once.** Only a hash is stored.

Full reference, with signature check: [docs/API.md](docs/API.md)

## Architecture

```mermaid
flowchart LR
    CSV[CSV, Excel or PDF upload] --> Q[Queue worker]
    API[API] --> DB
    Q --> R[TableReader<br/>validate and fingerprint]
    R -.->|new column names| P[A person matches<br/>the columns once]
    P -.-> Q
    R --> DB[(PostgreSQL)]
    DB --> E[MatchingEngine<br/>pure PHP]
    E --> S[Suggestions]
    E -.->|payments with no match| M[Decision trees<br/>suggest only]
    M -.-> S
    S --> DB
    DB --> UI[React screens]
    UI -->|confirm, reject, undo| L[Ledger<br/>locks and audit log]
    L --> DB
    L -->|new facts| E
    L -->|invoice paid| W[Webhook queue<br/>signed, retried]
```

1. An upload is queued, read, checked and stored. The original file is then deleted, because it holds bank data. A file waiting for its columns is kept for a day at most.
2. The engine collects candidates by invoice number, amount and name, scores them, then assigns from the highest score down. An invoice is never suggested for two payments.
3. Each decision goes through `Ledger`, which updates balances, the learned names and the audit log in one database transaction.
4. The engine runs again, since every decision teaches it something.

## Engineering decisions

- **Money is integer sen.** No floats in any calculation. Unclear input such as `1.300,50` is refused, not guessed.
- **Uploads are idempotent.** Each bank row has a fingerprint with a unique index. Two genuinely identical payments in one file are both kept.
- **Doubt is a question, not a guess.** If nothing tells money in from money out, or dates only make sense with the month first, the file waits for a person. Silently wrong is worse than slow.
- **The Excel reader is small and has limits.** It reads values only. It counts the bytes it really unpacks, refuses document types and entities, and refuses files that are cut off. A test unpacks a 44 MB sheet from a tiny zip and checks that memory stays low.
- **A PDF is read by a separate program with limits.** Poppler runs with fixed memory, time and page limits, so a broken file cannot take the app down. Only the rows are kept, not the PDF or its password.
- **The balance is the proof.** Reading a PDF is guesswork about positions, so the result is not trusted by itself. Swapped columns or a lost row break the running balance, and a person is asked.
- **A sent reminder is always recorded.** Even if the debt changed a second ago, the message has left. Refusing to save it would only hide that.
- **Background reads do not write the session.** Laravel saves the whole session at once. A poll that overlapped a click could put the old copy back and lose the message about that click.
- **The last part of a split is judged like the first.** Approved parts still count, a match made by hand is judged at that moment, and two parts confirmed at the same time wait for each other. Otherwise one person could still confirm a part alone.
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
| `app/Matching/SplitFinder.php`, `app/Actions/SplitAlerts.php` | Find possible split payments, and record who checked them |
| `app/Actions/Team.php` | People and roles |
| `app/Actions/Settings.php` | The rules each company chooses |
| `app/Support/Tenant.php`, `app/Http/Middleware/UseCompany.php` | Sets the current company on the connection |
| `app/Actions/AddInvoices.php`, `routes/api.php` | Invoices from the API |
| `app/Actions/Announce.php`, `app/Jobs/DeliverWebhook.php` | Webhook messages and retries |
| `app/Support/WebhookTarget.php` | Blocks internal addresses |
| `app/Actions/RefreshSuggestions.php` | Runs the engine and replaces old suggestions |
| `app/Learning`, `resources/model` | Models, the experiment, and its saved results |
| `app/Import/TableReader.php` | Finds the columns and reads the rows, for CSV, Excel and PDF alike |
| `app/Import/PdfStatement.php`, `app/Import/BalanceCheck.php` | Rebuilds the table of a PDF statement, and checks it with the running balance |
| `app/Support/Overdue.php`, `app/Actions/Reminders.php` | Who is late, and what was sent or paused |
| `app/Import/Xlsx.php` | Excel reader with fixed limits |
| `app/Http/Controllers/ColumnsController.php` | Preview, save and remove file formats |
| `app/Jobs` | Background processing |
| `app/Demo` | Data generator and benchmark |
| `app/Http/Controllers/DashboardController.php` | Dashboard figures, summed in PostgreSQL |
| `resources/js/charts` | Hand-written SVG charts, each with a table view |
| `resources/js/pages`, `parts` | React screens |

## Tests

```sh
php artisan test
php artisan padan:benchmark
php artisan padan:train      # optional, rewrites resources/model
```

194 tests cover company separation, settings, the API, webhooks, matching rules, CSV, Excel and PDF reading, saved formats, money handling, part payments, small write-offs, set-aside payments, approvals, split payments, reminders, roles, model suggestions, search, undo, stale decisions, dashboard sums and Excel formula injection. Tests fail the build if the rules or the model lose accuracy. CI also runs type checks, the frontend build and code style.

Two users claiming the same invoices at the same moment was checked by hand against a running server: 8 rounds, one winner each time, no double payment. The same was done with one person confirming a payment while another set it aside. That check is not part of CI.

## Known limits

- The model learned from invented data. Its suggestions on real statements may be worse, so watch the acceptance rate.
- Approval stops mistakes and simple fraud, not a dishonest admin. An admin can raise the limit, turn a rule off or create a second account. Both are written to the history.
- Split payments are found within a set period (7 days at first) and by name. A payer who waits longer, stays well under the limit on different invoices, or uses unrelated names is not flagged. Raising the limit clears warnings that no longer apply.
- Some warnings are false alarms. On 40 months of ordinary invented trade it raised 15 warnings for 3,947 payments. Real trade will differ.
- When a second person is required, a request holds its invoice. Parts that pay the same invoice are approved one after another, or released together by a supervisor's check.
- The matching points and roles are fixed in the code. The accuracy results and the access rules depend on them.
- Excel means `.xlsx`. Old `.xls` files and Excel files with a password must be saved again first.
- PDF reading was tested on 120 invented statements in five layouts, not on real ones. A scanned PDF has no text and cannot be read. Without a running balance nothing proves the result, so a person checks the first file of each kind.
- Reminders use one payment period for the whole company, counted from the invoice date. A customer is known by name only, so two spellings are two customers.
- A file must have a row with column names. The formats were tested with invented files, not with real statements from each bank.
- If a format is changed after some rows were added, uploading the same file again can add those rows twice, because their descriptions differ.
- The API accepts invoices, not bank payments.
- The current company is set per database connection, so a pooler such as PgBouncer must run in session mode.
- Adding someone who already has an account gives them access at once. They are not asked first.
- A webhook receiver can get the same message twice, or late. Each one has an id and a sequence number for that.
- The two lists refresh by polling, not WebSocket.
- `openspout` has an advisory about *reading* crafted files. This app only writes with it, and reads with its own reader. The fixed release needs PHP 8.4.

## Next

- Retrain the model on real decisions once there are enough of them.

## License

[MIT](LICENSE)
