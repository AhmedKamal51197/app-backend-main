<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - A paid order (service or project) is active at once: the orders still waiting for the
 *   freelancer's approval start now, with their project and proposal.
 * - The admin's decision on a dispute / cancel request is kept on the order.
 * - The reason of a declined refund has its own column (the client's reason stays).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('dispute_decision', 30)->nullable()->after('disputed_by');
            $table->timestamp('dispute_resolved_at')->nullable()->after('dispute_decision');
        });
        Schema::table('refund_requests', function (Blueprint $table) {
            $table->text('rejection_reason')->nullable()->after('reason');
        });

        DB::transaction(fn () => $this->moveExistingRows());
    }

    public function moveExistingRows(): void
    {
        DB::table('refund_requests')->where('status', 'rejected')->update(['rejection_reason' => DB::raw('reason')]);

        // decisions taken before the columns existed
        DB::table('orders')->whereNull('dispute_decision')
            ->where(fn ($query) => $query->where('status', 'cancelled')
                ->orWhere(fn ($q) => $q->where('status', 'refunded')->whereNotNull('disputed_by')))
            ->update(['dispute_decision' => 'client_favored', 'dispute_resolved_at' => DB::raw('COALESCE(cancelled_at, updated_at)')]);
        DB::table('orders')->whereNull('dispute_decision')
            ->whereIn('status', ['approval_pending', 'in_progress', 'release_pending', 'revision', 'released', 'completed'])
            ->whereNotNull('disputed_by')
            ->update(['dispute_decision' => 'rejected', 'dispute_resolved_at' => DB::raw('updated_at')]);

        // paid, still waiting for the freelancer: active from now on
        $projects = DB::table('orders')->where('status', 'approval_pending')->whereNull('deleted_at')
            ->where('orderable_type', 'App\Models\Project')->pluck('orderable_id');
        $open = DB::table('projects')->whereIn('id', $projects)->where('status', 'pending')->get(['id', 'selected_proposal_id']);

        DB::table('proposals')->whereIn('id', $open->pluck('selected_proposal_id')->filter())
            ->whereIn('status', ['pending', 'accepted'])->update(['status' => 'in_progress', 'updated_at' => now()]);
        DB::table('projects')->whereIn('id', $open->pluck('id'))
            ->update(['status' => 'in_progress', 'started_at' => now(), 'updated_at' => now()]);
        DB::table('orders')->where('status', 'approval_pending')
            ->update(['status' => 'in_progress', 'approved_at' => now(), 'updated_at' => now()]);
        // a cancel request that is declined or withdrawn must not bring the old status back
        DB::table('orders')->where('status_before_cancel', 'approval_pending')->update(['status_before_cancel' => 'in_progress']);
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['dispute_decision', 'dispute_resolved_at']));
        Schema::table('refund_requests', fn (Blueprint $table) => $table->dropColumn('rejection_reason'));
    }
};
