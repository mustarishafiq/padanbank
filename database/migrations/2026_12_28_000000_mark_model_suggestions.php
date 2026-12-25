<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pairings', fn (Blueprint $t) => $t->boolean('by_model')->default(false));
        // Model hanya boleh mencadang. "Pasti" kekal milik peraturan, walaupun kod tersilap.
        DB::statement("ALTER TABLE pairings ADD CONSTRAINT pairings_model_only_suggests CHECK (NOT by_model OR band IS DISTINCT FROM 'hijau')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE pairings DROP CONSTRAINT pairings_model_only_suggests');
        Schema::table('pairings', fn (Blueprint $t) => $t->dropColumn('by_model'));
    }
};
