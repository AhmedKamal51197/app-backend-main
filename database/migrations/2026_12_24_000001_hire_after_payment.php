<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hiring happens only after the client pays:
 * - the project checkout remembers which proposal is being paid for;
 * - proposals get the statuses the code already uses (disputed, refunded were missing);
 * - existing data: projects that were already paid get accepted / rejected proposals.
 */
return new class extends Migration
{
    private const STATUSES = "'pending','accepted','rejected','in_progress','completed','cancelled','cancel_pending','disputed','refunded'";

    public function up(): void
    {
        if (!Schema::hasColumn('payment_gateway_checkouts', 'proposal_id')) {
            Schema::table('payment_gateway_checkouts', function (Blueprint $table) {
                $table->unsignedBigInteger('proposal_id')->nullable()->after('payable_type');
            });
        }

        DB::statement('ALTER TABLE proposals MODIFY COLUMN status ENUM(' . self::STATUSES . ") NOT NULL DEFAULT 'pending'");

        // Paid projects (an order exists): the hired proposal is accepted (or keeps its later status),
        // the other proposals on the project are rejected.
        $paidProjectIds = DB::table('orders')
            ->where('orderable_type', 'App\\Models\\Project')
            ->pluck('orderable_id')
            ->unique();

        foreach ($paidProjectIds->chunk(200) as $chunk) {
            $projects = DB::table('projects')->whereIn('id', $chunk)->whereNotNull('selected_proposal_id')->get(['id', 'selected_proposal_id']);
            foreach ($projects as $project) {
                DB::table('proposals')->where('id', $project->selected_proposal_id)->where('status', 'pending')->update(['status' => 'accepted']);
                DB::table('proposals')->where('project_id', $project->id)->where('id', '!=', $project->selected_proposal_id)
                    ->where('status', 'pending')->update(['status' => 'rejected']);
            }
        }
    }

    public function down(): void
    {
        DB::table('proposals')->whereIn('status', ['disputed', 'refunded'])->update(['status' => 'cancelled']);
        DB::statement("ALTER TABLE proposals MODIFY COLUMN status ENUM('pending','accepted','rejected','in_progress','completed','cancelled','cancel_pending') NOT NULL DEFAULT 'pending'");

        if (Schema::hasColumn('payment_gateway_checkouts', 'proposal_id')) {
            Schema::table('payment_gateway_checkouts', function (Blueprint $table) {
                $table->dropColumn('proposal_id');
            });
        }
    }
};
