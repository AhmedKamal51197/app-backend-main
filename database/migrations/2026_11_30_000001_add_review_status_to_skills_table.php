<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keywords (skills) typed by users wait for admin review before they join
 * their category's list. Every existing skill stays approved.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('skills', function (Blueprint $table) {
            $table->string('status', 20)->default('approved')->index()->after('category_id');
            $table->foreignId('suggested_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('suggested_by');
        });
    }

    public function down(): void
    {
        Schema::table('skills', function (Blueprint $table) {
            $table->dropConstrainedForeignId('suggested_by');
            $table->dropColumn(['status', 'reviewed_at']);
        });
    }
};
