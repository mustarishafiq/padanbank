<?php

namespace Tests\Feature;

use App\Models\Pairing;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModelSuggestionTest extends TestCase
{
    use RefreshDatabase, UploadsFiles;

    private function suggested(): Pairing
    {
        $this->invoices('INV-1001,Kedai Maju,01/10/2026,1234.56');
        $this->bank('05/10/2026,IBG SITI ROSNAH,1234.56');

        return Pairing::sole();
    }

    public function test_model_suggestion_waits_for_a_person_and_teaches_the_name(): void
    {
        $p = $this->suggested();
        $this->assertSame([true, 'review', 'suggested'], [$p->by_model, $p->band, $p->status]);
        $this->get('/review?tab=review')->assertInertia(fn ($page) => $page->where('rows.data.0.pairing.by_model', true));
        $this->post('/matches/confirm-all');
        $this->assertSame('suggested', $p->refresh()->status);

        $this->post("/matches/{$p->id}/confirm")->assertSessionHas('notice');
        $this->get('/accuracy')->assertInertia(fn ($page) => $page->where('live.model', ['accepted' => 1, 'rejected' => 0])->where('live.rules.accepted', 0)->has('report.results.fees.later.combined'));

        // Next time the name is known, so the rules make the suggestion.
        $this->invoices('INV-1002,Kedai Maju,01/11/2026,888.00');
        $this->bank('05/11/2026,IBG SITI ROSNAH,888.00');
        $next = Pairing::latest('id')->first();
        $this->assertSame([false, 'certain'], [$next->by_model, $next->band]);
    }

    public function test_rejected_model_suggestion_does_not_return(): void
    {
        $this->post("/matches/{$this->suggested()->id}/reject");
        $this->assertSame('rejected', Pairing::sole()->status);
        $this->get('/accuracy')->assertInertia(fn ($page) => $page->where('live.model.rejected', 1));
    }

    public function test_database_refuses_a_certain_model_suggestion(): void
    {
        $p = $this->suggested();
        $this->expectException(QueryException::class);
        $p->update(['band' => 'certain']);
    }
}
