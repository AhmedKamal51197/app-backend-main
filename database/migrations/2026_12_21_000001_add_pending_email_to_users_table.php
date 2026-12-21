<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Email change: the new address waits here until its code is confirmed.
            $table->string('pending_email')->nullable()->after('email');
            $table->string('pending_email_otp_hash')->nullable()->after('pending_email');
            $table->timestamp('pending_email_otp_expires_at')->nullable()->after('pending_email_otp_hash');
            $table->timestamp('pending_email_otp_sent_at')->nullable()->after('pending_email_otp_expires_at');
            $table->unsignedTinyInteger('pending_email_otp_attempts')->default(0)->after('pending_email_otp_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['pending_email', 'pending_email_otp_hash', 'pending_email_otp_expires_at', 'pending_email_otp_sent_at', 'pending_email_otp_attempts']);
        });
    }
};
