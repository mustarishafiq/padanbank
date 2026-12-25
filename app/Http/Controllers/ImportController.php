<?php

namespace App\Http\Controllers;

use App\Import\SheetFile;
use App\Jobs\DropWaitingFile;
use App\Jobs\ProcessImport;
use App\Models\Import;
use App\Models\ImportFormat;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class ImportController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Imports', [
            'formats' => fn () => ImportFormat::latest('updated_at')->get()->map(fn (ImportFormat $f) => [
                ...$f->only('id', 'kind', 'name', 'uses'), 'columns' => $f->summary(),
            ]),
            'imports' => fn () => Import::with('user:id,name')->latest('id')->limit(15)->get()->map(fn (Import $i) => [
                ...$i->only('id', 'kind', 'filename', 'status', 'progress', 'added', 'duplicates', 'skipped', 'failure', 'format', 'note', 'question'),
                'errors' => $i->row_errors,
                'mine' => $i->user_id === auth()->id(),
                'by' => $i->user->name,
                'at' => $i->created_at->format('d/m/Y H:i'),
            ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(
            ['kind' => 'required|in:bank,invoice', 'file' => 'required|file|max:10240|extensions:csv,txt,xlsx,xls', 'ask' => 'boolean'],
            ['file.max' => 'The file is over 10 MB. Split it by month, then try again.', 'file.*' => 'Choose a CSV or Excel (.xlsx) file.'],
        );

        try {
            SheetFile::open($data['file']->getRealPath(), 1); // say at once if the file cannot be read at all
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        $ask = (bool) ($data['ask'] ?? false);
        $import = Import::create([
            'user_id' => $request->user()->id, 'kind' => $data['kind'],
            'filename' => mb_substr($data['file']->getClientOriginalName(), 0, 200),
            'path' => $data['file']->store('imports/'.Tenant::id()),
            ...$ask ? ['status' => 'columns', 'question' => 'You asked to choose the columns yourself.'] : [],
        ]);
        $ask ? DropWaitingFile::later($import) : ProcessImport::dispatch($import);

        return redirect('/upload');
    }
}
