<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - users: a ban with a duration (the account still signs in and withdraws).
 * - services / portfolios: who hid it and why, and whether it was ever approved
 *   (first review or a review after an edit).
 * - portfolios: reviewed by the admin like services. Existing works stay visible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('ban_duration', 20)->nullable();
            $table->timestamp('banned_at')->nullable()->index();
            $table->timestamp('ban_expires_at')->nullable();
        });
        Schema::table('services', function (Blueprint $table) {
            $table->string('hidden_by', 20)->nullable();
            $table->text('hidden_reason')->nullable();
            $table->timestamp('first_approved_at')->nullable();
        });
        Schema::table('portfolios', function (Blueprint $table) {
            $table->string('hidden_by', 20)->nullable();
            $table->text('hidden_reason')->nullable();
            $table->boolean('is_approved')->default(true);
            $table->timestamp('first_approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
        });

        // Until now only the admin could hide a service, and mostly the owner hid a work.
        DB::table('services')->where('hidden', true)->where('custom_offer', false)->update(['hidden_by' => 'admin']);
        DB::table('portfolios')->where('hidden', true)->update(['hidden_by' => 'provider']);
        // Approved now, or bought before: it was approved once.
        DB::table('services')
            ->where(fn ($query) => $query->where('is_approved', true)->orWhereIn('id', DB::table('service_packages')
                ->whereIn('id', DB::table('orders')->where('orderable_type', 'App\Models\ServicePackage')->select('orderable_id'))
                ->select('service_id')))
            ->update(['first_approved_at' => DB::raw('created_at')]);
        DB::table('portfolios')->update(['first_approved_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['ban_duration', 'banned_at', 'ban_expires_at']));
        Schema::table('services', fn (Blueprint $table) => $table->dropColumn(['hidden_by', 'hidden_reason', 'first_approved_at']));
        Schema::table('portfolios', fn (Blueprint $table) => $table->dropColumn(['hidden_by', 'hidden_reason', 'is_approved', 'first_approved_at', 'rejected_at', 'rejection_reason']));
    }
};
