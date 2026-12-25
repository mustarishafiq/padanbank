<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setiap baris perniagaan milik satu syarikat, dan PostgreSQL sendiri yang mengasingkannya.
 * Aplikasi menetapkan app.company_id pada sambungan. Tanpanya, tiada baris yang nampak dan tiada yang boleh ditulis.
 */
return new class extends Migration
{
    private const TABLES = ['imports', 'bank_transactions', 'invoices', 'pairings', 'invoice_pairing', 'payer_aliases', 'audit_logs'];

    /** Semakan kunci asing tak tertakluk pada RLS, jadi syarikat mesti sebahagian daripada kunci itu. */
    private const LINKS = [
        ['bank_transactions', 'import_id', 'imports', ''],
        ['invoices', 'import_id', 'imports', ''],
        ['pairings', 'bank_transaction_id', 'bank_transactions', ''],
        ['invoice_pairing', 'pairing_id', 'pairings', ' ON DELETE CASCADE'],
        ['invoice_pairing', 'invoice_id', 'invoices', ''],
    ];

    private const CURRENT = "NULLIF(current_setting('app.company_id', true), '')::bigint";

    public function up(): void
    {
        if (DB::scalar('SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname = current_user')) {
            throw new RuntimeException('Pengguna database ini superuser atau BYPASSRLS, jadi PostgreSQL tak akan mengasingkan syarikat. Guna pengguna biasa. Lihat README, bahagian "Run without Docker".');
        }

        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->bigInteger('approval_limit_sen')->default(1_000_000);
            $t->timestamps();
        });
        DB::statement('ALTER TABLE companies ADD CONSTRAINT companies_positive_limit CHECK (approval_limit_sen > 0)');

        Schema::create('memberships', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('user_id')->constrained();
            $t->string('role', 10)->default('staff');
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['user_id', 'company_id']);
        });
        DB::statement("ALTER TABLE memberships ADD CONSTRAINT memberships_known_role CHECK (role IN ('staff', 'penyelia', 'admin'))");

        if (DB::table('users')->exists()) {
            DB::statement("INSERT INTO companies (name, approval_limit_sen, created_at, updated_at) SELECT 'Syarikat pertama', approval_limit_sen, now(), now() FROM settings");
            DB::statement('INSERT INTO memberships (company_id, user_id, role, active, created_at, updated_at) SELECT c.id, u.id, u.role, u.active, now(), now() FROM users u, companies c ORDER BY u.id');
        }

        Schema::table('invoices', fn (Blueprint $t) => $t->dropUnique(['number']));
        Schema::table('bank_transactions', fn (Blueprint $t) => $t->dropUnique(['fingerprint']));
        Schema::table('payer_aliases', fn (Blueprint $t) => $t->dropUnique(['payer_key', 'customer']));

        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->foreignId('company_id')->nullable()->constrained());
            DB::statement("UPDATE {$table} SET company_id = (SELECT min(id) FROM companies)");
            DB::statement("ALTER TABLE {$table} ALTER company_id SET NOT NULL, ALTER company_id SET DEFAULT ".self::CURRENT);
        }
        foreach (['imports', 'bank_transactions', 'invoices', 'pairings'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->unique(['company_id', 'id']));
        }
        foreach (self::LINKS as [$table, $column, $parent, $rule]) {
            Schema::table($table, fn (Blueprint $t) => $t->dropForeign([$column]));
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_{$column}_same_company FOREIGN KEY (company_id, {$column}) REFERENCES {$parent} (company_id, id){$rule}");
        }

        // Unik dalam syarikat. Kalau unik untuk semua, ralat "dah ada" mendedahkan data syarikat lain.
        Schema::table('invoices', fn (Blueprint $t) => $t->unique(['company_id', 'number']));
        Schema::table('bank_transactions', fn (Blueprint $t) => $t->unique(['company_id', 'fingerprint']));
        Schema::table('payer_aliases', fn (Blueprint $t) => $t->unique(['company_id', 'payer_key', 'customer']));
        Schema::table('audit_logs', fn (Blueprint $t) => $t->index(['company_id', 'id']));

        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY"); // termasuk pemilik jadual
            DB::statement("CREATE POLICY one_company ON {$table} USING (company_id = ".self::CURRENT.') WITH CHECK (company_id = '.self::CURRENT.')');
        }

        Schema::dropIfExists('settings');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['role', 'active']));
    }

    public function down(): void
    {
        if (DB::table('companies')->count() > 1) {
            throw new RuntimeException('Ada lebih daripada satu syarikat. Mengundur akan mencampurkan data mereka, jadi ia dihentikan.');
        }
        foreach (self::TABLES as $table) {
            DB::statement("DROP POLICY one_company ON {$table}");
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }
        foreach (self::LINKS as [$table, $column]) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$table}_{$column}_same_company");
        }
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('company_id')); // indeksnya ikut terbuang
        }
        foreach (self::LINKS as [$table, $column, $parent, $rule]) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_{$column}_foreign FOREIGN KEY ({$column}) REFERENCES {$parent} (id){$rule}");
        }
        Schema::table('invoices', fn (Blueprint $t) => $t->unique('number'));
        Schema::table('bank_transactions', fn (Blueprint $t) => $t->unique('fingerprint'));
        Schema::table('payer_aliases', fn (Blueprint $t) => $t->unique(['payer_key', 'customer']));

        Schema::table('users', function (Blueprint $t) {
            $t->string('role', 10)->default('staff');
            $t->boolean('active')->default(true);
        });
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_known_role CHECK (role IN ('staff', 'penyelia', 'admin'))");
        DB::statement('UPDATE users u SET role = m.role, active = m.active FROM memberships m WHERE m.user_id = u.id');
        Schema::create('settings', function (Blueprint $t) {
            $t->id();
            $t->bigInteger('approval_limit_sen')->default(1_000_000);
        });
        DB::statement('ALTER TABLE settings ADD CONSTRAINT settings_single_row CHECK (id = 1 AND approval_limit_sen > 0)');
        DB::table('settings')->insert(['id' => 1, 'approval_limit_sen' => DB::table('companies')->value('approval_limit_sen') ?? 1_000_000]);
        Schema::dropIfExists('memberships');
        Schema::dropIfExists('companies');
    }
};
