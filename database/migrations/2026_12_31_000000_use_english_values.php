<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Stored codes were Malay words. Now they are English, like the rest of the system.
 * Written history (audit summaries, reasons on decided matches) is a record, so it is left as it was.
 */
return new class extends Migration
{
    private const BANDS = ['hijau' => 'certain', 'kuning' => 'review'];

    private const ROLES = ['penyelia' => 'supervisor'];

    private const REASONS = ['pindahan' => 'transfer', 'pulangan' => 'refund', 'faedah' => 'interest', 'lain' => 'other'];

    private const ACTIONS = [
        'sahkan' => 'confirm', 'tolak' => 'reject', 'batal' => 'undo', 'padan manual' => 'match', 'asingkan' => 'set aside', 'kembalikan' => 'restore',
        'mohon' => 'request', 'lulus' => 'approve', 'pulangkan' => 'send back', 'tarik balik' => 'withdraw', 'tutup baki' => 'close balance',
        'pengguna' => 'people', 'had kelulusan' => 'limit', 'sambungan' => 'integrations', 'syarikat' => 'company',
    ];

    public function up(): void
    {
        $this->translate(self::BANDS, self::ROLES, self::REASONS, self::ACTIONS, 'certain', 'supervisor');
        DB::table('users')->where('email', 'like', '%@contoh.test')->update(['email' => DB::raw("replace(email, '@contoh.test', '@example.test')")]);
    }

    public function down(): void
    {
        $this->translate(array_flip(self::BANDS), array_flip(self::ROLES), array_flip(self::REASONS), array_flip(self::ACTIONS), 'hijau', 'penyelia');
        DB::table('users')->where('email', 'like', '%@example.test')->update(['email' => DB::raw("replace(email, '@example.test', '@contoh.test')")]);
    }

    private function translate(array $bands, array $roles, array $reasons, array $actions, string $certain, string $supervisor): void
    {
        DB::statement('ALTER TABLE pairings DROP CONSTRAINT pairings_model_only_suggests');
        DB::statement('ALTER TABLE memberships DROP CONSTRAINT memberships_known_role');

        // The owner normally sees one company at a time. This change is for all of them, so lift that for this transaction only.
        $tables = ['pairings', 'bank_transactions', 'audit_logs'];
        foreach ($tables as $table) {
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
        }
        $this->rename('pairings', 'band', $bands);
        $this->rename('bank_transactions', 'set_aside_reason', $reasons);
        $this->rename('audit_logs', 'action', $actions);
        $this->rename('memberships', 'role', $roles);
        foreach ($tables as $table) {
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        }

        DB::statement("ALTER TABLE pairings ADD CONSTRAINT pairings_model_only_suggests CHECK (NOT by_model OR band IS DISTINCT FROM '{$certain}')");
        DB::statement("ALTER TABLE memberships ADD CONSTRAINT memberships_known_role CHECK (role IN ('staff', '{$supervisor}', 'admin'))");
    }

    private function rename(string $table, string $column, array $names): void
    {
        foreach ($names as $from => $to) {
            DB::table($table)->where($column, $from)->update([$column => $to]);
        }
    }
};
