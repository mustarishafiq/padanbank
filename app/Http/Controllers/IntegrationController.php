<?php

namespace App\Http\Controllers;

use App\Actions\Announce;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\Tenant;
use App\Support\WebhookTarget;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** API keys and the webhook of the current company. Admins only. */
class IntegrationController extends Controller
{
    public function index(Request $request): Response
    {
        $fresh = $request->session()->get('fresh');

        return Inertia::render('Integrations', [
            'base' => url('/api/v1'),
            'tokens' => fn () => ApiToken::where('company_id', Tenant::id())->whereNull('revoked_at')->with('creator:id,name')->latest('id')->get()->map(fn (ApiToken $t) => [
                ...$t->only('id', 'name', 'hint'), 'by' => $t->creator->name, 'at' => $t->created_at->format('d/m/Y'), 'used' => $t->last_used_at?->format('d/m/Y H:i'),
            ]),
            'webhook' => fn () => Webhook::first()?->only('url', 'active'),
            'received' => fn () => Invoice::whereNotNull('api_token_id')->count(),
            'sent' => fn () => WebhookDelivery::where('status', 'delivered')->count(),
            'waiting' => fn () => WebhookDelivery::where('status', 'pending')->exists(),
            'deliveries' => fn () => WebhookDelivery::latest('id')->limit(40)->get()->map(fn (WebhookDelivery $d) => [
                ...$d->only('id', 'type', 'status', 'attempts', 'error'), 'number' => $d->payload['invoice']['number'] ?? null, 'at' => $d->created_at->format('d/m/Y H:i'),
            ]),
            // Shown only once. Encrypted, because sessions are stored in the database.
            'fresh' => $fresh ? decrypt($fresh) : null,
        ]);
    }

    public function createToken(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:60'], ['name.*' => 'Enter a system name of up to 60 characters.']);
        $plain = 'pb_'.Str::random(40);
        DB::transaction(function () use ($request, $data, $plain) {
            ApiToken::create([
                'company_id' => Tenant::id(), 'created_by' => $request->user()->id, 'name' => $data['name'],
                'hash' => ApiToken::hash($plain), 'hint' => substr($plain, -4),
            ]);
            $this->log($request, "Created API key \"{$data['name']}\"");
        });

        return back()->with('fresh', encrypt(['kind' => 'token', 'value' => $plain]));
    }

    public function revokeToken(Request $request, int $id): RedirectResponse
    {
        $token = ApiToken::where('company_id', Tenant::id())->findOrFail($id);
        DB::transaction(function () use ($request, $token) {
            if (ApiToken::whereKey($token->id)->whereNull('revoked_at')->update(['revoked_at' => now()])) {
                $this->log($request, "Revoked API key \"{$token->name}\"");
            }
        });

        return back()->with('notice', "Key \"{$token->name}\" was revoked. The system using it is cut off at once.");
    }

    public function saveWebhook(Request $request): RedirectResponse
    {
        $data = $request->validate(['url' => 'required|string|max:500'], ['url.*' => 'Enter an address of up to 500 characters.']);
        try {
            WebhookTarget::resolve($data['url']);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }
        // A new secret for each address: the owner of the old address should not be able to sign for the new one.
        $secret = 'whsec_'.Str::random(40);
        DB::transaction(function () use ($request, $data, $secret) {
            Webhook::updateOrCreate([], ['url' => $data['url'], 'secret' => $secret, 'active' => true]);
            $this->log($request, 'Set the webhook to '.parse_url($data['url'], PHP_URL_HOST));
        });

        return back()->with('fresh', encrypt(['kind' => 'webhook', 'value' => $secret]));
    }

    public function stopWebhook(Request $request): RedirectResponse
    {
        DB::transaction(function () use ($request) {
            if (Webhook::where('active', true)->update(['active' => false])) {
                $this->log($request, 'Turned off the webhook');
            }
        });

        return back()->with('notice', 'Webhook turned off. Nothing more will be sent.');
    }

    public function testWebhook(Announce $announce): RedirectResponse
    {
        abort_unless(Webhook::where('active', true)->exists(), 404);
        $announce->test();

        return back()->with('notice', 'Test message sent. See the result in the list.');
    }

    public function retry(Announce $announce, int $id): RedirectResponse
    {
        $announce->retry(WebhookDelivery::findOrFail($id));

        return back()->with('notice', 'Trying again now.');
    }

    private function log(Request $request, string $summary): void
    {
        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'integrations', 'summary' => $summary]);
    }
}
