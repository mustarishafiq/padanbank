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

/** At least once: the receiver must ignore an id it has already seen. */
class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    /** Seconds between attempts. Six attempts over about 2 hours 36 minutes. */
    public const WAITS = [10, 60, 300, 1800, 7200];

    public int $tries = 10;

    public int $timeout = 20;

    public function __construct(public int $deliveryId)
    {
        $this->onQueue('webhooks'); // a slow receiver does not hold up matching
    }

    public function handle(): void
    {
        $delivery = WebhookDelivery::find($this->deliveryId);
        if ($delivery?->status !== 'pending') {
            return;
        }
        $hook = Webhook::first();
        if (! $hook?->active) {
            $delivery->update(['status' => 'failed', 'error' => 'The webhook was turned off before this was sent.']);

            return;
        }

        $code = null;
        try {
            $body = json_encode($delivery->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $response = Http::withOptions(WebhookTarget::options($hook->url))->sink('/dev/null')->timeout(5)->connectTimeout(3)
                ->withHeaders(['User-Agent' => 'PadanBank-Webhook', 'X-PadanBank-Signature' => self::signature($body, $hook->secret, time())])
                ->withBody($body, 'application/json')->post($hook->url);
            $code = $response->status();
            $error = $response->successful() ? null : "The receiver answered {$code}.";
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        } catch (ConnectionException) {
            $error = 'The receiver could not be reached, or did not answer within 5 seconds.';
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
        WebhookDelivery::whereKey($this->deliveryId)->where('status', 'pending')->update(['status' => 'failed', 'error' => 'The delivery stopped. Try again.']);
    }

    /** The time is signed together with the body, so a receiver can refuse an old copy. */
    public static function signature(string $body, string $secret, int $time): string
    {
        return "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", $secret);
    }
}
