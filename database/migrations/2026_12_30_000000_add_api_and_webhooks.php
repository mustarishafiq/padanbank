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
        // Tiada RLS di sini: kunci dicari sebelum syarikatnya diketahui.
        Schema::create('api_tokens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('created_by')->constrained('users');
            $t->string('name', 60);
            $t->char('hash', 64)->unique();
            $t->char('hint', 4);
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'id']);
        });

        // Invois datang daripada fail atau daripada API, tak pernah kedua-duanya.
        Schema::table('invoices', function (Blueprint $t) {
            $t->unsignedBigInteger('import_id')->nullable()->change();
            $t->unsignedBigInteger('api_token_id')->nullable();
            $t->foreign(['company_id', 'api_token_id'], 'invoices_api_token_same_company')->references(['company_id', 'id'])->on('api_tokens');
        });
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_one_source CHECK (num_nonnulls(import_id, api_token_id) = 1)');
        Schema::table('audit_logs', fn (Blueprint $t) => $t->unsignedBigInteger('user_id')->nullable()->change()); // null = sistem luar

        Schema::create('webhooks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->default(DB::raw(self::CURRENT))->unique()->constrained();
            $t->string('url', 500);
            $t->text('secret'); // disulitkan oleh aplikasi
            $t->boolean('active')->default(true);
            $t->timestamps();
        });

        Schema::create('webhook_deliveries', function (Blueprint $t) {
            $t->id(); // turut jadi nombor urutan untuk penerima
            $t->foreignId('company_id')->default(DB::raw(self::CURRENT))->constrained();
            $t->uuid('event_id')->unique();
            $t->string('type', 30);
            $t->jsonb('payload');
            $t->string('status', 10)->default('pending'); // pending | delivered | failed
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->unsignedSmallInteger('response_code')->nullable();
            $t->string('error', 200)->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'id']);
        });

        foreach (['webhooks', 'webhook_deliveries'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY one_company ON {$table} USING (company_id = ".self::CURRENT.') WITH CHECK (company_id = '.self::CURRENT.')');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhooks');
        // Gagal kalau ada invois daripada API, dan itu memang betul: ia tiada fail asal untuk dirujuk.
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoices_one_source, DROP CONSTRAINT invoices_api_token_same_company, DROP COLUMN api_token_id, ALTER import_id SET NOT NULL');
        DB::statement('ALTER TABLE audit_logs ALTER user_id SET NOT NULL');
        Schema::dropIfExists('api_tokens');
    }
};
