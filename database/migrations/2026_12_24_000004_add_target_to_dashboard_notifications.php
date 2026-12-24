<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard alerts point to the record they are about, so the card can open it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('dashboard_notifications', 'target_type')) {
            return;
        }

        Schema::table('dashboard_notifications', function (Blueprint $table) {
            $table->string('target_type', 40)->nullable()->after('type');
            $table->string('target_id', 64)->nullable()->after('target_type');
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('dashboard_notifications', 'target_type')) {
            return;
        }

        Schema::table('dashboard_notifications', function (Blueprint $table) {
            $table->dropColumn(['target_type', 'target_id']);
        });
    }
};
