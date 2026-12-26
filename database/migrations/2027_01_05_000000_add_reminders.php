<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CURRENT = "NULLIF(current_setting('app.company_id', true), '')::bigint";

    private const MESSAGES = [
        "Hi {customer},\n\nA friendly reminder that these invoices are past their due date:\n\n{invoices}\n\nTotal: {total}\n\nThis counts payments we received up to {date}. If you have paid since then, please send us the receipt.\n\nThank you,\n{company}",
        "Dear {customer},\n\nWe wrote to you before about these invoices, and they are still unpaid:\n\n{invoices}\n\nTotal: {total}\n\nThis counts payments we received up to {date}. Please pay this week, or tell us the date you will pay.\n\nThank you,\n{company}",
        "Dear {customer},\n\nThis is our final reminder for these overdue invoices:\n\n{invoices}\n\nTotal: {total}\n\nThis counts payments we received up to {date}. Please pay in full or contact us within 7 days, so that we can agree on what happens next.\n\n{company}",
    ];

    public function up(): void
    {
        $messages = DB::getPdo()->quote(json_encode(self::MESSAGES, JSON_THROW_ON_ERROR));
        DB::statement("ALTER TABLE companies ADD payment_terms_days smallint NOT NULL DEFAULT 30, ADD reminder_gap_days smallint NOT NULL DEFAULT 7, ADD reminder_messages jsonb NOT NULL DEFAULT {$messages}");
        DB::statement('ALTER TABLE companies ADD CONSTRAINT companies_sane_reminders CHECK (payment_terms_days BETWEEN 0 AND 180 AND reminder_gap_days BETWEEN 1 AND 60 AND jsonb_array_length(reminder_messages) = 3)');

        Schema::create('customer_contacts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->default(DB::raw(self::CURRENT))->constrained();
            $t->string('customer');
            $t->string('phone', 15)->nullable(); // digits with the country code, as WhatsApp wants it
            $t->string('email')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'customer']);
        });
        Schema::create('reminders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->default(DB::raw(self::CURRENT))->constrained();
            $t->foreignId('user_id')->constrained();
            $t->string('customer');
            $t->string('kind', 10); // sent | pause
            $t->unsignedSmallInteger('tone')->nullable(); // 1 friendly, 2 firm, 3 final
            $t->string('channel', 10)->nullable(); // whatsapp | email | other
            $t->jsonb('invoices')->default('[]'); // invoice numbers in the message
            $t->bigInteger('total_sen')->nullable();
            $t->text('message')->nullable();
            $t->date('until')->nullable();
            $t->string('note', 200)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'customer', 'id']);
        });
        DB::statement("ALTER TABLE reminders ADD CONSTRAINT reminders_complete CHECK ((kind = 'sent' AND tone BETWEEN 1 AND 3 AND channel IS NOT NULL AND total_sen > 0 AND message IS NOT NULL) OR (kind = 'pause' AND until IS NOT NULL))");
        DB::statement('CREATE INDEX invoices_unpaid_by_customer ON invoices (company_id, customer) WHERE balance_sen > 0');
        foreach (['customer_contacts', 'reminders'] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY one_company ON {$table} USING (company_id = ".self::CURRENT.') WITH CHECK (company_id = '.self::CURRENT.')');
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS invoices_unpaid_by_customer');
        Schema::dropIfExists('reminders');
        Schema::dropIfExists('customer_contacts');
        DB::statement('ALTER TABLE companies DROP CONSTRAINT companies_sane_reminders');
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn(['payment_terms_days', 'reminder_gap_days', 'reminder_messages']));
    }
};
