<?php

namespace App\Services\Portfolio;

use App\Events\LogExceptionEvent;
use App\Models\Portfolio;
use App\Services\Notification\UserNotifier;
use Exception;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * A class defines the admin portfolio service
 */
class AdminPortfolioService
{
    /**
     * List portfolios with analytics
     *
     * @param string $search
     * @param int $limit
     * @param int $page
     * @param string $hidden
     * @param string $orderBy
     *
     * @return LengthAwarePaginator
     */
    public function index(string $search, int $limit, int $page, string $hidden, string $orderBy, string $reviewStatus = ''): LengthAwarePaginator
    {
        $query = Portfolio::withCount('favorites')
            ->with(['user', 'category', 'subCategory', 'attachments', 'skills', 'skills.skill']);

        if (!empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($hidden !== '') {
            $query->where('hidden', (bool) $hidden);
        }

        match ($reviewStatus) {
            'approved' => $query->where('is_approved', true),
            'rejected' => $query->where('is_approved', false)->whereNotNull('rejected_at'),
            'under_review' => $query->where('is_approved', false)->whereNull('rejected_at'),
            default => null,
        };

        $query->orderBy('created_at', $orderBy === 'oldest' ? 'asc' : 'desc');

        return $query->paginate($limit, ['*'], 'page', $page);
    }


    /**
     * Toggle portfolio hidden status
     *
     * @param Portfolio $portfolio
     *
     * @return Portfolio
     */
    public function toggleHidden(Portfolio $portfolio, ?string $reason = null): Portfolio
    {
        $portfolio->toggleHiddenBy('admin', $reason);

        if ($portfolio->hidden) {
            $this->notify($portfolio, 'portfolio_hidden', $portfolio->hidden_reason);
        }

        return $this->loaded($portfolio);
    }

    /**
     * Approve a new or edited work: everyone sees it.
     */
    public function approve(Portfolio $portfolio): Portfolio
    {
        if (!$portfolio->is_approved) {
            $portfolio->update([
                'is_approved' => true,
                'first_approved_at' => $portfolio->first_approved_at ?? now(),
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);
            $this->notify($portfolio, 'portfolio_approved');
        }

        return $this->loaded($portfolio);
    }

    /**
     * Reject a work (optional reason shown to the freelancer).
     */
    public function reject(Portfolio $portfolio, ?string $reason = null): Portfolio
    {
        $reason = trim((string) $reason) ?: null;
        $portfolio->update(['is_approved' => false, 'rejected_at' => now(), 'rejection_reason' => $reason]);
        $this->notify($portfolio, 'portfolio_rejected', $reason);

        return $this->loaded($portfolio);
    }

    private function notify(Portfolio $portfolio, string $type, ?string $reason = null): void
    {
        UserNotifier::send($portfolio->user, $type,
            ['portfolio' => $portfolio->title, 'reason' => $reason],
            ['portfolio_id' => $portfolio->uuid],
            $type.':'.$portfolio->uuid.':'.now()->timestamp);
    }

    private function loaded(Portfolio $portfolio): Portfolio
    {
        return $portfolio->loadCount('favorites')
            ->load(['user', 'category', 'subCategory', 'attachments', 'skills', 'skills.skill']);
    }

    /**
     * Delete portfolio and all its attachments
     *
     * @param Portfolio $portfolio
     *
     * @return void
     *
     * @throws Exception
     */
    public function delete(Portfolio $portfolio): void
    {
        DB::beginTransaction();
        try {
            foreach ($portfolio->attachments as $attachment) {
                if (Storage::disk($attachment->disk)->exists($attachment->path)) {
                    Storage::disk($attachment->disk)->delete($attachment->path);
                }

                $attachment->delete();
            }

            $portfolio->delete();

            DB::commit();

        } catch (Exception $exception) {
            DB::rollBack();
            event(new LogExceptionEvent($exception));

            throw $exception;
        }
    }
}
