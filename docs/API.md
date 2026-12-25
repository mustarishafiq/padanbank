# PadanBank API

Send invoices in, ask for their status, and get told when one is paid. An admin creates the API key and the webhook on the **Integrations** page.

- Base address: `/api/v1`
- Every request needs `Authorization: Bearer pb_...`. The key decides the company. A request cannot choose another one.
- All money is integer sen. RM1,250.00 is `125000`.
- 120 requests per minute per key. After that the answer is `429` with `Retry-After`.

## Send invoices

`POST /invoices`, 1 to 500 at a time.

```sh
curl http://localhost:8000/api/v1/invoices \
  -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" \
  -d '{"invoices":[{"number":"INV-3001","customer":"Kedai Maju","date":"2026-11-02","amount_sen":125000}]}'
```

```json
{ "data": [{ "number": "INV-3001", "result": "created" }] }
```

| `result` | Meaning |
|---|---|
| `created` | Stored, and matching starts in the background |
| `exists` | Already stored with the same customer and amount. Nothing changed |
| `conflict` | Already stored with a different customer or amount. The first record is kept |

**Safe to repeat.** If a request times out, send it again. An invoice number is only stored once per company. A badly formed row rejects the whole request with `422`, so a batch is never half accepted.

## Ask for a status

`GET /invoices/INV-3001`

```json
{ "data": {
  "number": "INV-3001", "customer": "Kedai Maju", "date": "2026-11-02",
  "amount_sen": 125000, "paid_sen": 125000, "written_off_sen": 0, "balance_sen": 0,
  "status": "paid"
} }
```

`status` is `open`, `partial` or `paid`. An invoice is `paid` when nothing is left to collect, including a small closed balance.

`GET /invoices?status=partial` lists 100 at a time. Pass `next_cursor` back as `cursor` until it is `null`.

## Webhook

PadanBank sends a `POST` when an invoice changes.

| `type` | When |
|---|---|
| `invoice.paid` | The balance reached zero |
| `invoice.reopened` | A confirmed match on a paid invoice was undone |
| `ping` | An admin pressed the test button. No `invoice` field |

```json
{
  "id": "0b8f6c1e-5a0e-4a53-9d0e-2f3f0c6f7a11", "sequence": 418, "type": "invoice.paid",
  "created_at": "2026-11-05T02:14:09Z",
  "invoice": { "number": "INV-3001", "status": "paid", "balance_sen": 0 }
}
```

`invoice` has the same fields as the API. They are shortened here.

Answer with any `2xx` within 5 seconds. Anything else, including a redirect, is tried again after 10 seconds, 1 minute, 5 minutes, 30 minutes and 2 hours. After 6 failures an admin can resend it from the page.

**Your receiver must handle two things:**

1. **The same message twice.** Remember each `id` and ignore repeats.
2. **Messages out of order.** A retried message can arrive after a newer one. For each invoice, ignore a `sequence` lower than the last one you used.

### Check the signature

The header `X-PadanBank-Signature: t=1793844849,v1=5f2c...` signs the time and the exact body with your secret.

```php
$body = file_get_contents('php://input');
preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $_SERVER['HTTP_X_PADANBANK_SIGNATURE'] ?? '', $m) || exit(http_response_code(400));

$expected = hash_hmac('sha256', "{$m[1]}.{$body}", $secret);
if (! hash_equals($expected, $m[2]) || abs(time() - (int) $m[1]) > 300) {
    exit(http_response_code(400));
}
```

### Allowed addresses

Only public `https` addresses. The address is checked when it is saved and again before each message, and the connection is held to the IP that was checked. To test on your own machine, set `WEBHOOK_ALLOW_PRIVATE=true`. Never do that on a server.
