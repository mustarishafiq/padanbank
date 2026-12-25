<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_transactions', function (Blueprint $t) {
            $t->string('set_aside_reason', 20)->nullable();
            $t->string('set_aside_note', 200)->nullable();
            $t->foreignId('set_aside_by')->nullable()->constrained('users');
            $t->timestamp('set_aside_at')->nullable();
        });
        Schema::table('invoices', fn (Blueprint $t) => $t->bigInteger('written_off_sen')->default(0));
        Schema::table('invoice_pairing', fn (Blueprint $t) => $t->bigInteger('written_off_sen')->default(0));

        // One definition of the balance for every query, worked out by the database itself.
        DB::statement('ALTER TABLE invoices ADD COLUMN balance_sen bigint GENERATED ALWAYS AS (amount_sen - paid_sen - written_off_sen) STORED');
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoices_paid_within_amount');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_settled_within_amount CHECK (amount_sen > 0 AND paid_sen >= 0 AND written_off_sen >= 0 AND paid_sen + written_off_sen <= amount_sen)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoices_settled_within_amount');
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn('balance_sen'));
        Schema::table('invoices', fn (Blueprint $t) => $t->dropColumn('written_off_sen'));
        Schema::table('invoice_pairing', fn (Blueprint $t) => $t->dropColumn('written_off_sen'));
        Schema::table('bank_transactions', function (Blueprint $t) {
            $t->dropConstrainedForeignId('set_aside_by');
            $t->dropColumn(['set_aside_reason', 'set_aside_note', 'set_aside_at']);
        });
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_paid_within_amount CHECK (amount_sen > 0 AND paid_sen >= 0 AND paid_sen <= amount_sen)');
    }
};
