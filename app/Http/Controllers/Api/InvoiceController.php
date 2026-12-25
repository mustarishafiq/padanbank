<?php

namespace App\Http\Controllers\Api;

use App\Actions\AddInvoices;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => 'nullable|in:open,partial,paid', 'cursor' => 'nullable|string|max:500']);
        $page = Invoice::orderBy('id')
            ->when($data['status'] ?? null, fn ($q, $status) => match ($status) {
                'paid' => $q->where('balance_sen', 0),
                'open' => $q->whereColumn('balance_sen', 'amount_sen'),
                'partial' => $q->where('balance_sen', '>', 0)->whereColumn('balance_sen', '<', 'amount_sen'),
            })
            ->cursorPaginate(100);

        return response()->json(['data' => $page->getCollection()->map->forApi(), 'next_cursor' => $page->nextCursor()?->encode()]);
    }

    public function show(string $number): JsonResponse
    {
        $invoice = Invoice::firstWhere('number', $number);

        return $invoice ? response()->json(['data' => $invoice->forApi()]) : response()->json(['message' => 'Invoice not found.'], 404);
    }

    public function store(Request $request, AddInvoices $add): JsonResponse
    {
        $data = $request->validate([
            'invoices' => 'required|array|list|min:1|max:500',
            'invoices.*.number' => 'required|string|max:100|distinct:strict',
            'invoices.*.customer' => 'required|string|max:200',
            'invoices.*.date' => 'required|date_format:Y-m-d|after_or_equal:2000-01-01|before:2100-01-01',
            'invoices.*.amount_sen' => 'required|integer:strict|min:1|max:99999999999999',
        ]);
        $rows = array_map(fn ($r) => ['number' => $r['number'], 'customer' => $r['customer'], 'date' => $r['date'], 'amount_sen' => $r['amount_sen']], $data['invoices']);

        return response()->json(['data' => $add->run($rows, $request->attributes->get('token'))]);
    }
}
