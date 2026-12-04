<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Account deletion requested by the user: the account is closed at once
 * (`account_deleted_at`), and its personal data is wiped after the grace
 * period (`personal_data_purged_at`).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('account_deleted_at')->nullable()->index();
            $table->string('deletion_reason', 500)->nullable();
            $table->timestamp('personal_data_purged_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['account_deleted_at', 'deletion_reason', 'personal_data_purged_at']);
        });
    }
};
