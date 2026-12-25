<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessImport;
use App\Models\Import;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ImportController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Imports', [
            'imports' => fn () => Import::with('user:id,name')->latest('id')->limit(15)->get()->map(fn (Import $i) => [
                ...$i->only('id', 'kind', 'filename', 'status', 'progress', 'added', 'duplicates', 'skipped', 'failure'),
                'errors' => $i->row_errors,
                'by' => $i->user->name,
                'at' => $i->created_at->format('d/m/Y H:i'),
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(
            ['kind' => 'required|in:bank,invoice', 'file' => 'required|file|max:10240|extensions:csv,txt|mimetypes:text/plain,text/csv,application/csv'],
            ['file.max' => 'The file is over 10 MB. Split it by month, then try again.', 'file.*' => 'Choose a CSV file. If yours is an Excel file, save it as CSV first.'],
        );

        $import = Import::create([
            'user_id' => $request->user()->id, 'kind' => $data['kind'],
            'filename' => mb_substr($data['file']->getClientOriginalName(), 0, 200),
            'path' => $data['file']->store('imports/'.Tenant::id()),
        ]);
        ProcessImport::dispatch($import);

        return redirect('/upload');
    }
}
