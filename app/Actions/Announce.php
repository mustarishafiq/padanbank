<?php

namespace App\Actions;

use App\Jobs\DeliverWebhook;
use App\Models\Invoice;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tells other systems when an invoice's status changes.
 * The record and the job are written in the same transaction as the decision (the queue lives in the same database),
 * so a decision that is rolled back is never announced, and one that is saved is never missed.
 */
final class Announce
{
    /** @param list<int> $invoiceIds just touched; only those with a zero balance are sent */
    public function settled(array $invoiceIds): void
    {
        $this->invoices('invoice.paid', array_values(Invoice::whereIn('id', $invoiceIds)->where('balance_sen', 0)->pluck('id')->all()));
    }

    /** @param list<int> $invoiceIds */
    public function reopened(array $invoiceIds): void
    {
        $this->invoices('invoice.reopened', $invoiceIds);
    }

    public function test(): void
    {
        DB::transaction(fn () => $this->send('ping', []));
    }

    public function retry(WebhookDelivery $delivery): void
    {
        DB::transaction(function () use ($delivery) {
            // A conditional update: two clicks at once are still one delivery.
            $again = WebhookDelivery::whereKey($delivery->id)->where('status', 'failed')->update(['status' => 'pending', 'attempts' => 0, 'error' => null]);
            if (! $again) {
                throw new LedgerConflict('This delivery was already tried again. The list is now up to date.');
            }
            DeliverWebhook::dispatch($delivery->id);
        });
    }

    private function invoices(string $type, array $ids): void
    {
        if ($ids === [] || ! Webhook::where('active', true)->exists()) {
            return;
        }
        foreach (Invoice::whereIn('id', $ids)->orderBy('id')->get() as $invoice) {
            $this->send($type, ['invoice' => $invoice->forApi()]);
        }
    }

    private function send(string $type, array $data): void
    {
        $id = (string) Str::uuid();
        $delivery = WebhookDelivery::create(['event_id' => $id, 'type' => $type, 'payload' => []]);
        $delivery->update(['payload' => ['id' => $id, 'sequence' => $delivery->id, 'type' => $type, 'created_at' => now()->toIso8601ZuluString(), ...$data]]);
        DeliverWebhook::dispatch($delivery->id);
    }
}
