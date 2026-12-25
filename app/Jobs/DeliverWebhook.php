<?php

namespace App\Jobs;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\WebhookTarget;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/** Sekurang-kurangnya sekali: penerima mesti abaikan id yang dah pernah diterima. */
class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    /** Saat antara percubaan. Enam percubaan dalam lebih kurang 2 jam 36 minit. */
    public const WAITS = [10, 60, 300, 1800, 7200];

    public int $tries = 10;

    public int $timeout = 20;

    public function __construct(public int $deliveryId)
    {
        $this->onQueue('webhooks'); // penerima yang perlahan tak menahan kerja padanan
    }

    public function handle(): void
    {
        $delivery = WebhookDelivery::find($this->deliveryId);
        if ($delivery?->status !== 'pending') {
            return;
        }
        $hook = Webhook::first();
        if (! $hook?->active) {
            $delivery->update(['status' => 'failed', 'error' => 'Webhook dimatikan sebelum sempat dihantar.']);

            return;
        }

        $code = null;
        try {
            $body = json_encode($delivery->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $response = Http::withOptions(WebhookTarget::options($hook->url))->sink('/dev/null')->timeout(5)->connectTimeout(3)
                ->withHeaders(['User-Agent' => 'PadanBank-Webhook', 'X-PadanBank-Signature' => self::signature($body, $hook->secret, time())])
                ->withBody($body, 'application/json')->post($hook->url);
            $code = $response->status();
            $error = $response->successful() ? null : "Penerima menjawab {$code}.";
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (ConnectionException) {
            $error = 'Penerima tak dapat dihubungi, atau tak menjawab dalam 5 saat.';
        }

        $attempts = $delivery->attempts + 1;
        $wait = self::WAITS[$attempts - 1] ?? null;
        $delivery->update([
            'attempts' => $attempts, 'response_code' => $code, 'error' => $error,
            'status' => $error === null ? 'delivered' : ($wait === null ? 'failed' : 'pending'),
            'delivered_at' => $error === null ? now() : null,
        ]);
        if ($error !== null && $wait !== null) {
            $this->release($wait);
        }
    }

    public function failed(Throwable $e): void
    {
        WebhookDelivery::whereKey($this->deliveryId)->where('status', 'pending')->update(['status' => 'failed', 'error' => 'Penghantaran terhenti. Cuba semula.']);
    }

    /** Masa ditandatangani bersama isi, supaya salinan lama boleh ditolak oleh penerima. */
    public static function signature(string $body, string $secret, int $time): string
    {
        return "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret);
    }
}
