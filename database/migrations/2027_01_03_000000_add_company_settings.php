<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Rules that were fixed in the code are now chosen by each company. The defaults are the old values. */
return new class extends Migration
{
    private const REASONS = [
        'transfer' => 'Transfer between own accounts', 'refund' => 'Refund from a supplier', 'interest' => 'Interest or dividend',
        'deposit' => 'Deposit or advance', 'other' => 'Other',
    ];

    public function up(): void
    {
        Schema::table('companies', function (Blueprint $t) {
            $t->boolean('split_needs_approval')->default(false);
            $t->smallInteger('split_days')->default(7);
            $t->smallInteger('split_near_percent')->default(80);
            $t->bigInteger('write_off_limit_sen')->default(200);
            $t->jsonb('set_aside_reasons')->default(json_encode(array_values(self::REASONS)));
        });
        DB::statement('ALTER TABLE companies ADD CONSTRAINT companies_sane_settings CHECK (split_days BETWEEN 2 AND 31
            AND split_near_percent BETWEEN 50 AND 99 AND write_off_limit_sen BETWEEN 0 AND 10000 AND jsonb_array_length(set_aside_reasons) > 0)');

        // A payment keeps the words it was given, so changing the list later does not change the past.
        DB::statement('ALTER TABLE bank_transactions ALTER COLUMN set_aside_reason TYPE varchar(60)');
        $this->rename(self::REASONS, '');
    }

    public function down(): void
    {
        $this->rename(array_flip(self::REASONS), 'other');
        DB::statement('ALTER TABLE bank_transactions ALTER COLUMN set_aside_reason TYPE varchar(20)');
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['split_needs_approval', 'split_days', 'split_near_percent', 'write_off_limit_sen', 'set_aside_reasons']));
    }

    private function rename(array $names, string $unknown): void
    {
        // This change is for every company, so lift the one-company rule for this transaction only.
        DB::statement('ALTER TABLE bank_transactions NO FORCE ROW LEVEL SECURITY');
        if ($unknown !== '') {
            DB::table('bank_transactions')->whereNotNull('set_aside_reason')->whereNotIn('set_aside_reason', array_keys($names))->update(['set_aside_reason' => $unknown]);
        }
        foreach ($names as $from => $to) {
            DB::table('bank_transactions')->where('set_aside_reason', $from)->update(['set_aside_reason' => $to]);
        }
        DB::statement('ALTER TABLE bank_transactions FORCE ROW LEVEL SECURITY');
    }
};
