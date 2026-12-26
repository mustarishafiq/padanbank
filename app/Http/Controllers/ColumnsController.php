<?php

namespace App\Http\Controllers;

use App\Import\BalanceCheck;
use App\Import\Layout;
use App\Import\SheetFile;
use App\Import\Table;
use App\Import\TableReader;
use App\Jobs\ProcessImport;
use App\Models\AuditLog;
use App\Models\Import;
use App\Models\ImportFormat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** A file with unknown columns waits here. The answer is saved, so the same kind of file is never asked about again. */
class ColumnsController extends Controller
{
    /** Enough rows to judge the columns without reading a large file on every change. */
    private const PREVIEW = 300;

    private const GONE = 'This file was already handled. The list is now up to date.';

    public function show(Request $request, Import $import): JsonResponse
    {
        abort_unless($import->status === 'columns', 409, self::GONE);
        $tables = $this->tables($import);
        [$at, $header, $layout] = $this->choice($request, $import, $tables);
        $table = $tables[$at];
        $layout ??= $this->saved($import, $table, $header) ?? TableReader::guess($table, $header, $import->kind);

        $read = null;
        if ($layout->missing() === []) {
            $file = TableReader::read([[$table, $header]], $layout);
            $proof = $table->pdf() ? BalanceCheck::run($table, $header, $layout) : null;
            $dates = array_column($file['rows'], 'date');
            $read = [
                'rows' => array_slice($file['rows'], 0, 3), 'in' => count($file['rows']), 'out' => $file['skipped'],
                'sen' => array_sum(array_column($file['rows'], 'amount_sen')), 'bad' => count($file['errors']), 'errors' => array_slice($file['errors'], 0, 3),
                'proof' => $proof ? ['rows' => $proof['rows'], 'proved' => $proof['proved'], 'wrong' => array_slice($proof['wrong'], 0, 3), 'wrong_count' => count($proof['wrong'])] : null,
                'from' => $dates ? min($dates) : null, 'to' => $dates ? max($dates) : null,
            ];
        }
        $below = array_filter($table->below($header), fn ($cells) => trim(implode('', $cells)) !== '');

        return response()->json([
            'sheets' => array_map(fn (Table $t) => $t->name, $tables), 'sheet' => $at,
            'headers' => array_map(fn ($cells) => implode(', ', array_filter(array_map(trim(...), $cells), fn ($c) => $c !== '')), $table->top()), 'header' => $header,
            'names' => array_map(fn (int $c) => trim($table->rows[$header][$c] ?? ''), range(0, max(0, $table->width() - 1))),
            'sample' => array_slice(array_map(fn ($cells) => array_map(fn ($c) => mb_substr(trim($c), 0, 60), $cells), array_values($below)), 0, 4),
            'columns' => (object) $layout->columns, 'month_first' => $layout->monthFirst, 'read' => $read,
            'partial' => ! $table->pdf() && count($table->rows) >= self::PREVIEW, 'pdf' => $table->pdf(),
        ]);
    }

    public function store(Request $request, Import $import): RedirectResponse
    {
        $name = $request->validate(['name' => 'required|string|max:60'], ['name.*' => 'Give this format a name of up to 60 characters.'])['name'];
        if ($import->status !== 'columns') {
            return back()->with('problem', self::GONE);
        }
        $tables = $this->tables($import);
        [$at, $header, $layout] = $this->choice($request, $import, $tables);
        $cells = $tables[$at]->rows[$header];
        if ($layout === null || $layout->missing() !== []) {
            throw ValidationException::withMessages(['columns' => 'Choose a column for every field that is needed.']);
        }
        if (TableReader::read([[new Table('', [1 => $cells]), 0]], $layout)['rows'] !== []) {
            throw ValidationException::withMessages(['columns' => 'The header row you chose is a payment or invoice. Choose the row with the column names.']);
        }

        $saved = DB::transaction(function () use ($request, $import, $layout, $cells, $name) {
            // Only one person can answer.
            if (! Import::whereKey($import->id)->where('status', 'columns')->update(['status' => 'queued', 'question' => null])) {
                return false;
            }
            ImportFormat::updateOrCreate(
                ['kind' => $import->kind, 'signature' => Layout::signature($cells)],
                ['name' => $name, 'columns' => $layout->columns, 'headers' => array_map(fn ($c) => mb_substr($c, 0, 60), $cells), 'month_first' => $layout->monthFirst],
            );
            $this->log($request, "Saved the file format \"{$name}\"");

            return true;
        });
        if (! $saved) {
            return back()->with('problem', self::GONE);
        }
        ProcessImport::dispatch($import->refresh(), checked: true);

        return redirect('/upload')->with('notice', "Format \"{$name}\" saved. Files like this are now read without asking.");
    }

    public function discard(Import $import): RedirectResponse
    {
        return $import->discard('The file was deleted before it was read.')
            ? back()->with('notice', 'File deleted. Nothing from it was added.')
            : back()->with('problem', self::GONE);
    }

    public function forget(Request $request, ImportFormat $format): RedirectResponse
    {
        DB::transaction(function () use ($request, $format) {
            if (ImportFormat::whereKey($format->id)->delete()) {
                $this->log($request, "Removed the file format \"{$format->name}\"");
            }
        });

        return back()->with('notice', "Format \"{$format->name}\" removed. Rows already added stay.");
    }

    /** @return non-empty-list<Table> */
    private function tables(Import $import): array
    {
        try {
            $readings = SheetFile::open(Storage::path($import->path), self::PREVIEW);
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
        $known = TableReader::find($readings, $import->kind);
        foreach ($known ? $readings : [] as $tables) {
            if (in_array($known->tables[0][0], $tables, true)) {
                return array_values(array_filter($tables, fn (Table $t) => $t->rows !== []));
            }
        }

        return TableReader::widest($readings) ?: abort(422, 'This file is empty.');
    }

    /** @return array{int, int, Layout|null} sheet, header row, and the columns if the person has chosen any */
    private function choice(Request $request, Import $import, array $tables): array
    {
        $data = $request->validate([
            'sheet' => 'nullable|integer|min:0', 'header' => 'nullable|integer|min:1', 'month_first' => 'boolean',
            'columns' => 'nullable|array', 'columns.*' => 'array|max:3', 'columns.*.*' => 'integer|min:0|max:99|distinct',
        ]);
        $known = isset($data['sheet']) ? null : TableReader::find([$tables], $import->kind);
        $at = min((int) ($data['sheet'] ?? ($known ? array_search($known->tables[0][0], $tables, true) : 0)), count($tables) - 1);
        $table = $tables[$at];
        $header = (int) ($data['header'] ?? ($known ? $known->tables[0][1] : 0));
        if (! isset($table->top()[$header])) {
            $header = TableReader::likelyHeader($table);
        }
        if (! isset($data['columns'])) {
            return [$at, $header, null];
        }
        $columns = [];
        foreach (Layout::fields($import->kind) as $field) {
            $picked = array_values(array_filter(array_map(intval(...), $data['columns'][$field] ?? []), fn ($c) => $c < $table->width()));
            if ($picked !== []) {
                $columns[$field] = $field === 'description' ? $picked : [$picked[0]];
            }
        }

        return [$at, $header, new Layout($import->kind, $columns, $request->boolean('month_first'))];
    }

    private function saved(Import $import, Table $table, int $header): ?Layout
    {
        return ImportFormat::where(['kind' => $import->kind, 'signature' => Layout::signature($table->rows[$header])])->first()?->layout();
    }

    private function log(Request $request, string $summary): void
    {
        AuditLog::create(['user_id' => $request->user()->id, 'action' => 'format', 'summary' => $summary]);
    }
}
