<?php

namespace App\Http\Controllers;

use App\Import\PdfPassword;
use App\Import\PdfStatement;
use App\Import\PdfWords;
use App\Import\SheetFile;
use App\Jobs\DropWaitingFile;
use App\Jobs\ProcessImport;
use App\Models\Import;
use App\Models\ImportFormat;
use App\Support\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
                ...$i->only('id', 'kind', 'filename', 'status', 'progress', 'added', 'duplicates', 'skipped', 'failure', 'format', 'note', 'question', 'proof'),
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
            ['kind' => 'required|in:bank,invoice', 'file' => 'required|file|max:10240|extensions:csv,txt,xlsx,xls,pdf', 'ask' => 'boolean', 'password' => 'nullable|string|max:128'],
            ['file.max' => 'The file is over 10 MB. Split it by month, then try again.', 'file.*' => 'Choose a CSV, Excel (.xlsx) or PDF file.'],
        );

        try {
            // Say at once if the file cannot be read at all.
            $path = $data['file']->getRealPath();
            $pdf = SheetFile::isPdf($path) ? $this->rowsOfPdf($path, $data['kind'], $data['password'] ?? null) : null;
            $pdf ?? SheetFile::open($path, 1);
        } catch (PdfPassword $e) {
            throw ValidationException::withMessages(['password' => $e->getMessage()]);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        $ask = (bool) ($data['ask'] ?? false);
        $import = Import::create([
            'user_id' => $request->user()->id, 'kind' => $data['kind'],
            'filename' => mb_substr($data['file']->getClientOriginalName(), 0, 200),
            'path' => $pdf ?? $data['file']->store('imports/'.Tenant::id()),
            ...$ask ? ['status' => 'columns', 'question' => 'You asked to choose the columns yourself.'] : [],
        ]);
        $ask ? DropWaitingFile::later($import) : ProcessImport::dispatch($import);

        return redirect('/upload');
    }

    /** Only the rows are kept. The PDF itself, with addresses and account numbers, and its password never are. */
    private function rowsOfPdf(string $path, string $kind, ?string $password): string
    {
        if ($kind !== 'bank') {
            throw new InvalidArgumentException('PDF works for bank statements only. Upload invoices as CSV or Excel.');
        }
        $rows = SheetFile::pack(PdfStatement::table(PdfWords::read($path, $password)));
        Storage::put($to = 'imports/'.Tenant::id().'/'.Str::uuid().SheetFile::FROM_PDF, $rows);

        return $to;
    }
}
