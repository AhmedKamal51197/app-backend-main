<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A report can be about something: a project, a service, a work or a user.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('reports', 'reportable_type')) {
            return;
        }

        Schema::table('reports', function (Blueprint $table) {
            $table->string('reportable_type')->nullable()->after('user_id');
            $table->unsignedBigInteger('reportable_id')->nullable()->after('reportable_type');
            $table->index(['reportable_type', 'reportable_id']);
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('reports', 'reportable_type')) {
            return;
        }

        Schema::table('reports', function (Blueprint $table) {
            $table->dropIndex(['reportable_type', 'reportable_id']);
            $table->dropColumn(['reportable_type', 'reportable_id']);
        });
    }
};
