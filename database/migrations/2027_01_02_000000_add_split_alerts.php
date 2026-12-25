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
        Schema::create('split_alerts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->default(DB::raw(self::CURRENT))->constrained();
            $t->string('payer');
            $t->string('reason', 10); // near | invoice
            $t->bigInteger('total_sen');
            $t->bigInteger('limit_sen'); // the approval limit when the group was found
            $t->date('first_date');
            $t->date('last_date');
            $t->foreignId('checked_by')->nullable()->constrained('users');
            $t->timestamp('checked_at')->nullable();
            $t->string('note', 200)->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'id']);
        });
        Schema::create('split_alert_payments', function (Blueprint $t) {
            $t->foreignId('company_id')->default(DB::raw(self::CURRENT))->constrained();
            $t->foreignId('split_alert_id');
            $t->foreignId('bank_transaction_id')->index();
            $t->primary(['split_alert_id', 'bank_transaction_id']);
            // Foreign key checks are not subject to RLS, so the company is part of the key.
            $t->foreign(['company_id', 'split_alert_id'])->references(['company_id', 'id'])->on('split_alerts')->cascadeOnDelete();
            $t->foreign(['company_id', 'bank_transaction_id'])->references(['company_id', 'id'])->on('bank_transactions');
        });
        DB::statement('ALTER TABLE split_alerts ADD CONSTRAINT split_alerts_checked_with_note CHECK ((checked_by IS NULL) = (checked_at IS NULL) AND (checked_at IS NULL) = (note IS NULL))');
        foreach (['split_alerts', 'split_alert_payments'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY one_company ON {$table} USING (company_id = ".self::CURRENT.') WITH CHECK (company_id = '.self::CURRENT.')');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('split_alert_payments');
        Schema::dropIfExists('split_alerts');
    }
};
