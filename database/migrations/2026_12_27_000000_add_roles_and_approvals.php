<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('role', 10)->default('staff'); // staff | penyelia (supervisor) | admin
            $t->boolean('active')->default(true);
            $t->boolean('must_change_password')->default(false);
        });
        // An existing installation must have at least one admin.
        DB::statement("UPDATE users SET role = 'admin' WHERE id = (SELECT min(id) FROM users)");

        Schema::create('settings', function (Blueprint $t) {
            $t->id();
            $t->bigInteger('approval_limit_sen')->default(1_000_000);
        });
        DB::table('settings')->insert(['id' => 1]);

        Schema::table('pairings', function (Blueprint $t) {
            $t->foreignId('requested_by')->nullable()->constrained('users');
            $t->timestamp('requested_at')->nullable();
            $t->boolean('close_balance')->default(false);
            $t->string('return_note', 200)->nullable();
        });

        DB::statement("ALTER TABLE users ADD CONSTRAINT users_known_role CHECK (role IN ('staff', 'penyelia', 'admin'))");
        DB::statement('ALTER TABLE settings ADD CONSTRAINT settings_single_row CHECK (id = 1 AND approval_limit_sen > 0)');
        // Two-person rule: the requester cannot be the approver, even if the code is wrong.
        DB::statement("ALTER TABLE pairings ADD CONSTRAINT pairings_two_people CHECK (status <> 'confirmed' OR requested_by IS NULL OR decided_by <> requested_by)");
        DB::statement("ALTER TABLE pairings ADD CONSTRAINT pairings_pending_has_requester CHECK (status <> 'pending' OR requested_by IS NOT NULL)");
        DB::statement('DROP INDEX pairings_one_confirmed');
        DB::statement("CREATE UNIQUE INDEX pairings_one_decided ON pairings (bank_transaction_id) WHERE status IN ('confirmed', 'pending')");
    }

    public function down(): void
    {
        DB::statement("DELETE FROM pairings WHERE status = 'pending'");
        DB::statement('DROP INDEX pairings_one_decided');
        DB::statement("CREATE UNIQUE INDEX pairings_one_confirmed ON pairings (bank_transaction_id) WHERE status = 'confirmed'");
        DB::statement('ALTER TABLE pairings DROP CONSTRAINT pairings_two_people, DROP CONSTRAINT pairings_pending_has_requester');
        Schema::table('pairings', function (Blueprint $t) {
            $t->dropConstrainedForeignId('requested_by');
            $t->dropColumn(['requested_at', 'close_balance', 'return_note']);
        });
        Schema::dropIfExists('settings');
        DB::statement('ALTER TABLE users DROP CONSTRAINT users_known_role');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['role', 'active', 'must_change_password']));
    }
};
