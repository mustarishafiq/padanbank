<?php

namespace Tests\Feature;

use App\Jobs\DeliverWebhook;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Pairing;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\Role;
use App\Support\Tenant;
use App\Support\WebhookTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ApiTest extends TestCase
{
    use RefreshDatabase, UploadsFiles;

    private function key(?Company $company = null): array
    {
        $plain = 'pb_'.fake()->unique()->regexify('[a-z]{40}');
        ApiToken::create(['company_id' => $company->id ?? $this->company->id, 'created_by' => $this->user->id, 'name' => 'Invoice system', 'hash' => ApiToken::hash($plain), 'hint' => substr($plain, -4)]);

        return ['Authorization' => "Bearer {$plain}"];
    }

    private static function row(string $number, int $sen = 50_000, string $customer = 'Kedai Maju'): array
    {
        return ['number' => $number, 'customer' => $customer, 'date' => '2026-10-01', 'amount_sen' => $sen];
    }

    private function hook(): void
    {
        config(['services.webhooks.allow_private' => true]);
        Webhook::create(['url' => 'http://127.0.0.1:9/receive', 'secret' => 'secret']);
    }

    public function test_key_is_required_and_stops_working_when_revoked(): void
    {
        $key = $this->key();
        $this->getJson('/api/v1/invoices')->assertUnauthorized();
        $this->get('/api/v1/invoices', ['Authorization' => 'Bearer pb_wrong'])->assertUnauthorized()->assertJsonStructure(['message']);
        $this->getJson('/api/v1/invoices', $key)->assertOk();
        ApiToken::query()->update(['revoked_at' => now()]);
        $this->getJson('/api/v1/invoices', $key)->assertUnauthorized();
    }

    public function test_sending_the_same_invoices_again_adds_nothing(): void
    {
        $key = $this->key();
        $send = fn (array ...$rows) => array_column($this->postJson('/api/v1/invoices', ['invoices' => $rows], $key)->assertOk()->json('data'), 'result');
        $this->assertSame(['created', 'created'], $send(self::row('INV-1'), self::row('INV-2')));
        $this->assertSame(['exists', 'created', 'conflict'], $send(self::row('INV-1'), self::row('INV-3'), self::row('INV-2', 99)));
        $this->assertSame([3, 50_000], [Invoice::count(), Invoice::firstWhere('number', 'INV-2')->amount_sen]);
        $this->assertSame(['Received 1 new invoice from "Invoice system"', null], array_values(AuditLog::latest('id')->first()->only('summary', 'user_id')));
        $this->actingAs($this->user)->get('/history')->assertInertia(fn ($p) => $p->where('logs.data.0.by', 'Other system'));
    }

    public function test_bad_rows_reject_the_whole_request(): void
    {
        $key = $this->key();
        $bad = [
            [self::row('A'), self::row('A')], [self::row('A', 0)], [[...self::row('A'), 'amount_sen' => '500.00']], [[...self::row('A'), 'amount_sen' => 10.5]],
            [[...self::row('A'), 'date' => '01/10/2026']], [self::row('A', 1, ' ')], [], ['x' => self::row('A')],
        ];
        foreach ($bad as $rows) {
            $this->postJson('/api/v1/invoices', ['invoices' => $rows], $key)->assertUnprocessable();
        }
        $this->assertSame(0, Invoice::count());
    }

    public function test_api_invoice_is_matched_and_its_status_is_readable(): void
    {
        $key = $this->key();
        $this->bank('05/10/2026,IBG KEDAI MAJU INV/2026/001,300.00');
        $this->postJson('/api/v1/invoices', ['invoices' => [self::row('INV/2026/001'), self::row('INV-9')]], $key)->assertOk();
        $this->post('/matches/'.Pairing::sole()->id.'/confirm');
        $this->getJson('/api/v1/invoices/INV/2026/001', $key)->assertOk()->assertExactJson(['data' => [
            ...self::row('INV/2026/001'), 'paid_sen' => 30_000, 'written_off_sen' => 0, 'balance_sen' => 20_000, 'status' => 'partial',
        ]]);
        foreach (['partial' => 'INV/2026/001', 'open' => 'INV-9'] as $status => $number) {
            $this->assertSame([$number], array_column($this->getJson("/api/v1/invoices?status={$status}", $key)->json('data'), 'number'));
        }
        $this->getJson('/api/v1/invoices/TIADA', $key)->assertNotFound();
    }

    public function test_list_pages_through_everything_once(): void
    {
        $key = $this->key();
        $this->postJson('/api/v1/invoices', ['invoices' => array_map(fn ($n) => self::row("INV-{$n}"), range(1, 230))], $key)->assertOk();
        $seen = [];
        $cursor = '';
        do {
            $page = $this->getJson('/api/v1/invoices?cursor='.$cursor, $key)->assertOk()->json();
            array_push($seen, ...array_column($page['data'], 'number'));
        } while ($cursor = $page['next_cursor']);
        $this->assertSame([230, 230], [count($seen), count(array_unique($seen))]);
    }

    public function test_key_only_reaches_its_own_company(): void
    {
        $other = Company::create(['name' => 'Other Shop']);
        $mine = $this->key();
        $theirs = $this->key($other);
        $this->postJson('/api/v1/invoices', ['invoices' => [self::row('INV-1')], 'company_id' => $other->id], $mine)->assertOk();
        $this->getJson('/api/v1/invoices/INV-1', $theirs)->assertNotFound();
        $this->assertSame([], $this->getJson('/api/v1/invoices', $theirs)->json('data'));
        $this->assertSame('created', $this->postJson('/api/v1/invoices', ['invoices' => [self::row('INV-1', 7)]], $theirs)->json('data.0.result'));
    }

    public function test_keys_are_limited_separately(): void
    {
        [$a, $b] = [$this->key(), $this->key()];
        for ($i = 0; $i < 120; $i++) {
            $this->getJson('/api/v1/invoices/x', $a);
        }
        $this->getJson('/api/v1/invoices/x', $a)->assertTooManyRequests();
        $this->getJson('/api/v1/invoices/x', $b)->assertNotFound();
    }

    public function test_paid_and_reopened_are_announced_once_and_signed(): void
    {
        $this->hook();
        Http::fake(['*' => Http::response('', 204)]);
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG KEDAI MAJU INV1001,498.50');
        $id = Pairing::sole()->id;
        $this->post("/matches/{$id}/confirm");
        Http::assertNothingSent(); // a balance is left
        $this->post("/matches/{$id}/close-balance")->assertSessionHas('notice');
        $this->post("/matches/{$id}/undo")->assertSessionHas('notice');

        $sent = Http::recorded()->map(fn ($pair) => $pair[0]);
        $this->assertSame(['invoice.paid', 'invoice.reopened'], $sent->map(fn ($r) => $r['type'])->all());
        $this->assertSame([['paid', 49_850, 150], ['open', 0, 0]], $sent->map(fn ($r) => [$r['invoice']['status'], $r['invoice']['paid_sen'], $r['invoice']['written_off_sen']])->all());
        $this->assertGreaterThan($sent[0]['sequence'], $sent[1]['sequence']);
        preg_match('/^t=(\d+),v1=(\w{64})$/', $sent[0]->header('X-PadanBank-Signature')[0], $m);
        $this->assertSame(hash_hmac('sha256', $m[1].'.'.$sent[0]->body(), 'secret'), $m[2]);
        $this->assertSame(2, WebhookDelivery::where('status', 'delivered')->count());
    }

    public function test_cancelled_decision_announces_nothing(): void
    {
        $this->hook();
        Http::fake();
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,500.00');
        $this->bank('05/10/2026,IBG KEDAI MAJU INV1001,500.00');
        config(['queue.default' => 'database']);
        DB::beginTransaction();
        $this->post('/matches/'.Pairing::sole()->id.'/confirm');
        $this->assertSame([1, 1], [WebhookDelivery::count(), DB::table('jobs')->where('queue', 'webhooks')->count()]);
        DB::rollBack();
        $this->assertSame([0, 0], [WebhookDelivery::count(), DB::table('jobs')->count()]);
    }

    public function test_failed_delivery_is_retried_then_given_up_and_can_be_sent_again(): void
    {
        $this->hook();
        $down = true;
        Http::fake(function () use (&$down) {
            return Http::response('', $down ? 500 : 200);
        });
        $this->user->membership->update(['role' => Role::Admin]);
        $this->actingAs($this->user)->post('/integrations/webhook/test');
        $delivery = WebhookDelivery::sole();
        $this->assertSame(['pending', 1, 500], [$delivery->status, $delivery->attempts, $delivery->response_code]);
        for ($i = 0; $i < 9; $i++) {
            (new DeliverWebhook($delivery->id))->handle();
        }
        $this->assertSame(['failed', 6], [$delivery->refresh()->status, $delivery->attempts]);

        $down = false;
        $this->post("/integrations/deliveries/{$delivery->id}/retry")->assertSessionHas('notice');
        $this->assertSame(['delivered', 1, null], [$delivery->refresh()->status, $delivery->attempts, $delivery->error]);
        $this->from('/')->post("/integrations/deliveries/{$delivery->id}/retry")->assertSessionHas('problem');
    }

    public function test_webhook_cannot_reach_the_internal_network(): void
    {
        foreach (['127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '255.255.255.255',
            '::1', '::', '::ffff:127.0.0.1', '::ffff:8.8.8.8', '64:ff9b::7f00:1', '2002:7f00:1::', 'fe80::1', 'fd00::1', 'ff02::1'] as $ip) {
            $this->assertFalse(WebhookTarget::isPublic($ip), $ip);
        }
        foreach (['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111'] as $ip) {
            $this->assertTrue(WebhookTarget::isPublic($ip), $ip);
        }

        $this->user->membership->update(['role' => Role::Admin]);
        $this->actingAs($this->user)->from('/integrations');
        foreach (['http://8.8.8.8/x', 'https://127.0.0.1/x', 'https://localhost/x', 'https://[::1]/x', 'https://2130706433/x', 'https://a:b@8.8.8.8/x', 'ftp://8.8.8.8', 'not an address'] as $url) {
            $this->post('/integrations/webhook', ['url' => $url])->assertSessionHasErrors('url');
        }
        $this->assertSame(0, Webhook::count());
        $this->post('/integrations/webhook', ['url' => 'https://8.8.8.8/x'])->assertSessionHasNoErrors();

        // An address that turns internal after it was saved is also refused when sending.
        Http::fake();
        Webhook::query()->update(['url' => 'https://127.0.0.1/x']);
        $this->post('/integrations/webhook/test');
        Http::assertNothingSent();
        $this->assertStringContainsString('internal network', WebhookDelivery::sole()->error);
    }

    public function test_secrets_are_shown_once_and_never_stored_plainly(): void
    {
        $this->user->membership->update(['role' => Role::Admin]);
        $this->actingAs($this->user)->from('/integrations')->post('/integrations/keys', ['name' => 'Online shop']);
        $plain = $this->get('/integrations')->viewData('page')['props']['fresh']['value'];
        $this->get('/integrations')->assertInertia(fn ($p) => $p->where('fresh', null)->where('tokens.0.hint', substr($plain, -4)));
        $this->getJson('/api/v1/invoices', ['Authorization' => "Bearer {$plain}"])->assertOk();
        $this->assertStringNotContainsString($plain, json_encode(DB::table('api_tokens')->get()));

        $this->post('/integrations/webhook', ['url' => 'https://8.8.8.8/x']);
        $secret = $this->get('/integrations')->viewData('page')['props']['fresh']['value'];
        $this->assertNotSame($secret, DB::table('webhooks')->value('secret'));
        $this->assertSame($secret, Webhook::sole()->secret);
    }

    public function test_only_admin_of_this_company_manages_keys(): void
    {
        $this->actingAs($this->user)->get('/integrations')->assertRedirect('/');
        $this->post('/integrations/keys', ['name' => 'x'])->assertRedirect('/');
        $this->key();
        $other = Company::create(['name' => 'Other Shop']);
        $admin = User::factory()->member(Role::Admin, $other)->create();
        $this->actingAs($admin)->post('/integrations/keys/'.ApiToken::sole()->id.'/revoke')->assertNotFound();
        $this->assertNull(ApiToken::sole()->revoked_at);
        Tenant::use($this->company->id);
    }
}
