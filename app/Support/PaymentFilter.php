<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Search and filter for Review. Shared by the list, the tab counts and "Confirm all", so all three always mean the same set. */
final readonly class PaymentFilter
{
    private function __construct(public string $search, public ?string $month) {}

    public static function from(Request $request): self
    {
        $search = $request->input('q');
        $month = $request->input('month');

        return new self(
            is_string($search) ? mb_substr(trim($search), 0, 100) : '',
            is_string($month) && preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $month) ? $month : null,
        );
    }

    public function apply(Builder $payments): Builder
    {
        return $payments
            ->when($this->month, fn ($q) => $q->whereBetween('bank_transactions.date', ["{$this->month}-01", date('Y-m-t', strtotime("{$this->month}-01"))]))
            ->when($this->search !== '', fn ($q) => $q->where(function ($q) {
                $like = '%'.addcslashes($this->search, '%_\\').'%';
                $q->where('description', 'ilike', $like)->orWhere('reference', 'ilike', $like)
                    ->orWhereHas('pairing.invoices', fn ($i) => $i->where('number', 'ilike', $like)->orWhere('customer', 'ilike', $like));
                try {
                    $q->orWhere('amount_sen', Money::parse($this->search)); // "1,300" or "RM1300.00"
                } catch (InvalidArgumentException) {
                    // Not an amount.
                }
            }));
    }
}
