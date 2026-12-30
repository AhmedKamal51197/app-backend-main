<?php

namespace App\Services\Users;


use App\Http\Resources\Admin\User\UserMiniResource;
use App\Models\Role;
use App\Models\Order;
use App\Enums\OrderStatusEnum;
use App\Models\ServicePackage;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * A class defines the users service
 */
class UsersService
{
    /**
     * Get all users with analytics
     *
     * @param string $search
     * @param int $perPage
     * @param int $page
     * @param string $role
     * @param string $active
     * @param string $order_by
     *
     * @return array
     */
    public function index(string $search, int $perPage, int $page, string $role, string $active, string $order_by, string $banned = ''): array
    {
        $query = User::query()->with(['country', 'avatar', 'roles'])->withCount(['projects', 'services']);

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($role === 'both') {
            // client and freelancer with the same account
            $query->whereHas('roles', fn ($q) => $q->where('name', 'seeker'))
                ->whereHas('roles', fn ($q) => $q->where('name', 'provider'));
        } elseif ($role) {
            $roleId = Role::where('name', $role)->value('id');
            if ($roleId) {
                $query->whereHas('roles', function ($q) use ($roleId) {
                    $q->where('id', $roleId);
                });
            }
        }

        if ($active !== '') {
            $query->where('active', (bool) $active);
        }

        if ($banned !== '') {
            $query->banned((bool) $banned);
        }

        $query->orderBy('created_at', $order_by === 'oldest' ? 'asc' : 'desc');

        $users = $query->paginate($perPage, ['*'], 'page', $page);

        return [
            'users' => $users,
            'analytics' => $this->getUserAnalytics(),
            'meta' => [
                'total_pages' => $users->lastPage(),
                'current_page' => $users->currentPage(),
                'total_items' => $users->total(),
                'per_page' => $users->perPage()
            ],
        ];
    }

    /**
     * Get all users by role
     *
     * @param string $search
     * @param string $role
     * @param int $perPage
     *
     * @return LengthAwarePaginator
     */
    public function indexByRole(string $search, string $role, int $perPage = Setting::PAGE_RESULT_LIMIT): LengthAwarePaginator
    {
        $roleId = Role::where('name', $role)->value('id');

        $query = User::query()
            ->with(['country', 'avatar'])
            ->orderByDesc('created_at')
            ->whereHas('roles', function ($query) use ($roleId) {
                $query->where('id', $roleId);
            });
        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        return $query->paginate($perPage);
    }

    /**
     * Get user analytics
     *
     * @return array
     */
    private function getUserAnalytics(): array
    {
        $adminRoles = ['admin', 'secretary', 'root'];

        return [
            'all_users' => User::count(),
            'banned' => User::query()->banned()->count(),
            'providers' => User::whereHas('roles', fn($q) => $q->where('name', 'provider'))->count(),
            'seekers' => User::whereHas('roles', fn($q) => $q->where('name', 'seeker'))->count(),
            // counted in providers and in seekers too
            'both' => User::whereHas('roles', fn($q) => $q->where('name', 'provider'))
                ->whereHas('roles', fn($q) => $q->where('name', 'seeker'))->count(),
            'admins' => User::whereHas('roles', fn($q) => $q->whereIn('name', $adminRoles))->count(),
            'active_seekers' => User::whereHas('roles', fn($q) => $q->where('name', 'seeker'))->where('active', true)->count(),
            'active_providers' => User::whereHas('roles', fn($q) => $q->where('name', 'provider'))->where('active', true)->count(),
        ];
    }


    /**
     * Count projects per state. "pending" is split: waiting for admin review
     * (is_approved = false), rejected by an admin (rejected_at set) and open for
     * proposals (is_approved = true).
     */
    private function projectBuckets(\Illuminate\Database\Eloquent\Builder $query): array
    {
        $rows = (clone $query)
            ->toBase()
            ->selectRaw('projects.status as status, projects.is_approved as is_approved, (projects.rejected_at is not null) as is_rejected, count(*) as total')
            ->groupByRaw('projects.status, projects.is_approved, (projects.rejected_at is not null)')
            ->get();

        $buckets = [
            'total' => 0,
            'under_review' => 0,
            'rejected' => 0,
            'open' => 0,
            'in_progress' => 0,
            'completed' => 0,
            'cancelled' => 0,
            'cancel_pending' => 0,
            'disputed' => 0,
            'refunded' => 0,
            'draft' => 0,
        ];

        foreach ($rows as $row) {
            $count = (int) $row->total;
            $buckets['total'] += $count;

            $key = $row->status === \App\Enums\ProjectStatusEnum::PENDING->value
                ? ((bool) $row->is_approved ? 'open' : ((bool) $row->is_rejected ? 'rejected' : 'under_review'))
                : $row->status;

            $buckets[$key] = ($buckets[$key] ?? 0) + $count;
        }

        return $buckets;
    }

    /**
     * Count service orders per state, for one side of the account
     * (seeker_id = services bought, provider_id = services sold).
     */
    private function serviceOrderBuckets(User $user, string $side): array
    {
        $rows = Order::query()
            ->where($side, $user->id)
            ->where('orderable_type', ServicePackage::class)
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $sum = fn (OrderStatusEnum ...$statuses) => (int) $rows->only(array_column($statuses, 'value'))->sum();

        $completed = $sum(OrderStatusEnum::COMPLETED, OrderStatusEnum::RELEASED);
        $cancelled = $sum(OrderStatusEnum::CANCELLED, OrderStatusEnum::REJECTED, OrderStatusEnum::REFUNDED);

        return [
            'total' => (int) $rows->sum(),
            // everything still open: waiting, in progress, revision, cancel request, dispute
            'active' => (int) $rows->sum() - $completed - $cancelled,
            'completed' => $completed,
            'cancelled' => $cancelled,
        ];
    }

    /**
     * Get detailed analytics for a specific user
     *
     * @param User $user
     * @return array
     */
    public function getUserDetailedAnalytics(User $user): array
    {
        return [
            'orders_count' => $user->completedProjects(),
            'completed_projects' => $user->completedProjectsCount(),
            'completed_projects_budget' => $user->completedProjectsBudget(),
            'active_services' => $user->activeServicesCount(),
            'active_services_budget' => $user->activeServicesBudget(),
            'completed_services' => $user->completedServicesCount(),
            'cancelled_services' => $user->cancelledServicesCount(),
            'projects_active' => $user->activeProjectsCount(),
            'projects_pending' => $user->pendingProjectsCount(),
            'projects_under_review' => $user->underReviewProjectsCount(),
            'projects_rejected' => $user->rejectedProjectsCount(),
            'projects_cancelled' => $user->cancelledProjectsCount(),
            // Owned projects split by the state shown in the projects list
            // (the buckets add up to `total`).
            'projects' => $this->projectBuckets($user->projects()->getQuery()),
            // Projects the user works on as freelancer.
            'worked_projects' => $this->projectBuckets($user->workedProjects()->getQuery()),
            // Service orders of each side of the account.
            'ordered_services' => $this->serviceOrderBuckets($user, 'seeker_id'),
            'sold_services' => $this->serviceOrderBuckets($user, 'provider_id'),
            'platform_net_profit' => $user->platformNetProfit(),
        ];
    }

    /**
     * Show user details with related data and analytics
     *
     * @param User $user
     *
     * @return User
     */
    public function show(User $user): User
    {
        $user->loadCount(['projects', 'services', 'portfolios']);

         $user->load([
            'avatar',
            // The user's own country (seekers have no KYC country).
            'country',
            'latestKyc.country',
            'latestKyc.attachments',
            'projects' => function ($query) {
                $query->withCount('proposals');
            },
            'projects.category',
            'projects.subCategory',
            'projects.selectedProposal',
            'projects.selectedProposal.user',
            'paymentRequests',
            'reports',
            'roles',
            'category',
            'userSubCategories.subCategory',
            'userSkills.skill',
            'workedProjects' => function ($query) {
                $query->withCount('proposals');
            },
            'workedProjects.user',
            'workedProjects.category',
            'workedProjects.selectedProposal',
            'portfolios.category',
            'portfolios.subCategory',
            'portfolios.attachments',
            'portfolios.skills.skill'
        ]);

        $user->ordered_services = $user->orderedServices()->get();

        $this->loadServicesWithSalesData($user);

        $user->analytics = $this->getUserDetailedAnalytics($user);

        return $user;
    }

    /**
     * Load services with sales data
     *
     * @param User $user
     * @return void
     */
    private function loadServicesWithSalesData(User $user): void
    {
        $user->load([
            'services' => function ($query) {
                $query->with(['category', 'subCategory'])
                ->withCount([
                    'packages as purchase_count' => function ($q) {
                        $q->join('orders', 'orders.orderable_id', '=', 'service_packages.id')
                          ->where('orders.orderable_type', ServicePackage::class)
                          ->whereIn('orders.status', ['completed', 'released']);
                    }
                ])->withSum([
                    'packages as total_revenue' => function ($q) {
                        $q->join('orders', 'orders.orderable_id', '=', 'service_packages.id')
                          ->where('orders.orderable_type', ServicePackage::class)
                          ->whereIn('orders.status', ['completed', 'released']);
                    }
                ], 'orders.price')
                ->addSelect([
                    'first_package_price' => ServicePackage::selectRaw('price')
                        ->whereColumn('service_id', 'services.id')
                        ->orderBy('id')
                        ->limit(1)
                ]);
            }
        ]);

        // Ensure total_revenue is 0 when purchase_count is 0
        $user->services->each(function ($service) {
            $service->total_revenue = $service->total_revenue ?? 0;
        });
    }

    /**
     * Toggle user's active status
     *
     * @param User $user
     *
     * @return User
     */
    public function toggleActive(User $user): User
    {
        $user->update(['active' => !$user->active]);

        // disabled = signed out everywhere, now
        if (!$user->active) {
            $user->tokens()->update(['revoked' => true]);
        }

        return $user;
    }

    /**
     * Get users chart data
     *
     * @param string $period
     * @param string|null $role
     *
     * @return array
     */
    public function getChart(string $period = 'month', ?string $role = null): array
    {
        $query = User::query();
        if ($role) {
            $query->whereHas('roles', fn($q) => $q->where('name', $role));
        }

        if ($period === 'week') {
            $data = (clone $query)
                ->selectRaw('YEAR(created_at) as year, WEEK(created_at) as week, COUNT(*) as count')
                ->where('created_at', '>=', now()->subWeeks(12))
                ->groupBy('year', 'week')
                ->orderBy('year')
                ->orderBy('week')
                ->get()
                ->map(fn($item) => ['period' => "Week {$item->week}, {$item->year}", 'count' => $item->count]);
        } else {
            [$dateFormat, $timeFilter] = match($period) {
                'year' => ['YEAR(created_at)', now()->subYears(5)],
                default => ['DATE_FORMAT(created_at, "%Y-%m")', now()->subMonths(12)]
            };

            $data = (clone $query)
                ->selectRaw("$dateFormat as period, COUNT(*) as count")
                ->where('created_at', '>=', $timeFilter)
                ->groupBy('period')
                ->orderBy('period')
                ->get()
                ->map(fn($item) => ['period' => $item->period, 'count' => $item->count]);
        }

        return ['total' => $data->sum('count'), 'data' => $data];
    }

    /**
     * Get users status analytics
     *
     * @return array
     */
    public function getStatusAnalytics(): array
    {
        return [
            'seekers' => [
                'total' => User::whereHas('roles', fn($q) => $q->where('name', 'seeker'))->count(),
                'active' => User::whereHas('roles', fn($q) => $q->where('name', 'seeker'))->where('active', true)->count(),
                'inactive' => User::whereHas('roles', fn($q) => $q->where('name', 'seeker'))->where('active', false)->count(),
            ],
            'providers' => [
                'total' => User::whereHas('roles', fn($q) => $q->where('name', 'provider'))->count(),
                'active' => User::whereHas('roles', fn($q) => $q->where('name', 'provider'))->where('active', true)->count(),
                'inactive' => User::whereHas('roles', fn($q) => $q->where('name', 'provider'))->where('active', false)->count(),
            ],
        ];
    }

    /**
     * Get top spenders and earners
     *
     * @param int $limit
     *
     * @return array
     */
    public function getTopUsers(): array
    {
        $topLimit = 5;
        $topSeekers = User::whereHas('roles', fn($q) => $q->where('name', 'seeker'))
            ->withCount(['seekerOrders as orders_count' => fn($q) => $q->whereIn('status', ['completed', 'released'])])
            ->withSum(['seekerOrders as total_spending' => fn($q) => $q->whereIn('status', ['completed', 'released'])], 'price')
            ->withCount(['projects'])
            ->with('avatar')
            ->having('total_spending', '>', 0)
            ->orderByDesc('total_spending')
            ->limit($topLimit)
            ->get();

        $topProviders = User::whereHas('roles', fn($q) => $q->where('name', 'provider'))
            ->withCount(['providerOrders as orders_count' => fn($q) => $q->whereIn('status', ['completed', 'released'])])
            ->withSum(['providerOrders as total_income' => fn($q) => $q->whereIn('status', ['completed', 'released'])], 'price')
            ->withCount(['projects', 'services'])
            ->with('avatar')
            ->having('total_income', '>', 0)
            ->orderByDesc('total_income')
            ->limit($topLimit)
            ->get();

        return [
            'top_seekers' => UserMiniResource::collection($topSeekers),
            'top_providers' => UserMiniResource::collection($topProviders)
        ];
    }

    /**
     * Get complete users analytics
     *
     * @param string $period
     * @param string|null $role
     *
     * @return array
     */
    public function usersAnalytics(string $period = 'month', ?string $role = null): array
    {
        return [
            'chart' => $this->getChart($period, $role),
            'status' => $this->getStatusAnalytics(),
            'top_users' => $this->getTopUsers()
        ];
    }
}
