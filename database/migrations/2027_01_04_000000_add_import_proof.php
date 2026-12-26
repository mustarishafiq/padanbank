<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** PDF statements: how many rows agree with the running balance. */
    public function up(): void
    {
        Schema::table('imports', fn (Blueprint $t) => $t->jsonb('proof')->nullable());
    }

    public function down(): void
    {
        Schema::table('imports', fn (Blueprint $t) => $t->dropColumn('proof'));
    }
};
