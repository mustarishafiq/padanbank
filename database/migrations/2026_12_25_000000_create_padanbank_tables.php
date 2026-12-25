<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->string('kind', 10); // bank | invoice
            $t->string('filename');
            $t->string('path')->nullable();
            $t->string('status', 10)->default('queued'); // queued | reading | matching | done | failed
            $t->unsignedSmallInteger('progress')->default(0);
            $t->unsignedInteger('added')->default(0);
            $t->unsignedInteger('duplicates')->default(0);
            $t->unsignedInteger('skipped')->default(0);
            $t->jsonb('row_errors')->default('[]');
            $t->text('failure')->nullable();
            $t->timestamps();
        });

        Schema::create('bank_transactions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('import_id')->constrained();
            $t->date('date');
            $t->text('description');
            $t->string('reference')->default('');
            $t->bigInteger('amount_sen');
            $t->char('fingerprint', 64)->unique();
            $t->timestamps();
        });

        Schema::create('invoices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('import_id')->constrained();
            $t->string('number')->unique();
            $t->string('customer');
            $t->date('date');
            $t->bigInteger('amount_sen');
            $t->bigInteger('paid_sen')->default(0);
            $t->timestamps();
        });

        Schema::create('pairings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('bank_transaction_id')->constrained();
            $t->string('status', 10); // suggested | confirmed | rejected
            $t->string('band', 10)->nullable(); // hijau (certain) | kuning (needs review); null for a match made by hand
            $t->unsignedSmallInteger('score')->nullable();
            $t->jsonb('reasons')->default('[]');
            $t->bigInteger('difference_sen');
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'band']);
        });

        Schema::create('invoice_pairing', function (Blueprint $t) {
            $t->foreignId('pairing_id')->constrained()->cascadeOnDelete();
            $t->foreignId('invoice_id')->constrained();
            $t->bigInteger('allocated_sen')->default(0);
            $t->primary(['pairing_id', 'invoice_id']);
            $t->index('invoice_id');
        });

        Schema::create('payer_aliases', function (Blueprint $t) {
            $t->id();
            $t->string('payer_key');
            $t->string('customer');
            $t->unsignedInteger('times')->default(1);
            $t->timestamps();
            $t->unique(['payer_key', 'customer']);
        });

        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->string('action', 30);
            $t->text('summary');
            $t->timestamp('created_at')->useCurrent();
        });

        // The last guard: even if the code is wrong, the database refuses impossible money data.
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_paid_within_amount CHECK (amount_sen > 0 AND paid_sen >= 0 AND paid_sen <= amount_sen)');
        DB::statement('ALTER TABLE bank_transactions ADD CONSTRAINT bank_transactions_positive CHECK (amount_sen > 0)');
        DB::statement("CREATE UNIQUE INDEX pairings_one_confirmed ON pairings (bank_transaction_id) WHERE status = 'confirmed'");
        DB::statement("CREATE UNIQUE INDEX pairings_one_suggested ON pairings (bank_transaction_id) WHERE status = 'suggested'");
    }

    public function down(): void
    {
        foreach (['audit_logs', 'payer_aliases', 'invoice_pairing', 'pairings', 'invoices', 'bank_transactions', 'imports'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
