<?php

namespace App\Actions;

use App\Jobs\DeliverWebhook;
use App\Models\Invoice;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Beritahu sistem luar bila status invois berubah.
 * Rekod dan giliran ditulis dalam transaksi yang sama dengan keputusan itu (queue ada dalam database yang sama),
 * jadi keputusan yang dibatalkan tak pernah dihantar, dan yang disimpan tak pernah terlepas.
 */
final class Announce
{
    /** @param list<int> $invoiceIds yang baru disentuh; hanya yang bakinya kini sifar dihantar */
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
            // Kemas kini bersyarat: dua klik serentak tetap satu penghantaran.
            $again = WebhookDelivery::whereKey($delivery->id)->where('status', 'failed')->update(['status' => 'pending', 'attempts' => 0, 'error' => null]);
            if (! $again) {
                throw new LedgerConflict('Penghantaran ini dah dicuba semula. Senarai telah dikemas kini.');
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
