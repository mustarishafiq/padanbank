<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CURRENT = "NULLIF(current_setting('app.company_id', true), '')::bigint";

    public function up(): void
    {
        Schema::create('import_formats', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->default(DB::raw(self::CURRENT))->constrained();
            $t->string('kind', 10);
            $t->char('signature', 64); // hash of the header row
            $t->string('name', 60);
            $t->jsonb('columns'); // field => [column positions]
            $t->jsonb('headers');
            $t->boolean('month_first')->default(false);
            $t->unsignedInteger('uses')->default(0);
            $t->timestamps();
            $t->unique(['company_id', 'kind', 'signature']);
        });
        DB::statement('ALTER TABLE import_formats ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE import_formats FORCE ROW LEVEL SECURITY');
        DB::statement('CREATE POLICY one_company ON import_formats USING (company_id = '.self::CURRENT.') WITH CHECK (company_id = '.self::CURRENT.')');

        // A new status, "columns": the file waits until a person says which column holds what.
        Schema::table('imports', function (Blueprint $t) {
            $t->string('format', 60)->nullable();
            $t->text('note')->nullable();
            $t->string('question', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('imports', fn (Blueprint $t) => $t->dropColumn(['format', 'note', 'question']));
        Schema::dropIfExists('import_formats');
    }
};
