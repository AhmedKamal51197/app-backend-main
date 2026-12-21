<?php

namespace App\Services\Analysis;

use App\Models\Commission;
use App\Models\Order;
use App\Models\Rate;
use App\Models\Refund;
use App\Models\User;
use App\Services\Order\AdminOrderService;
use App\Services\Project\AdminProjectService;
use App\Services\Service\AdminServiceService;
use Illuminate\Support\Facades\DB;

/**
 * A class defines the analysis service
 */
class AnalysisService
{
    public function __construct(
        protected AdminProjectService $adminProjectService,
        protected AdminServiceService $adminServiceService,
        protected AdminOrderService $adminOrderService
    ) {}

    /**
     * Get the analysis
     *
     * @return array
     */
    public function analysis(): array
    {
        return [
            'total_users' => $this->getTotalUsers(),
            'users_by_role' => $this->getUsersByRole(),
            // Fixed keys for the cards: providers + seekers + admins = total_users.
            'users_by_type' => $this->getUsersByType(),
            'total_admins' => $this->getUsersByType()['admins'],
            'total_orders' => $this->getTotalOrders(),
            'orders_status' => $this->getOrdersByStatus(),
            'total_revenue' => $this->getTotalRevenue(),
            'average_order_value' => $this->getAverageOrderValue(),
            'customer_satisfaction' => $this->getAverageCustomerSatisfaction(),
            'revenue_last_year' => $this->getRevenueLastYear(),
            'user_growth' => $this->getUserGrowth(),
            'refunds' => $this->getMonthlyRefunds(),
            'projects_analytics' => $this->adminProjectService->getAnalytics('monthly'),
            'services_analytics' => $this->adminServiceService->getAnalytics('monthly'),
            'orders_analytics' => $this->adminOrderService->getAnalytics('monthly'),
            // Every dispute (service or project order) in one place, including resolved ones.
            'disputes' => $this->getDisputes(),
        ];
    }

    /**
     * Get the total users
     *
     * @return mixed
     */
    private function getTotalUsers(): mixed
    {
        return User::count();
    }

    /**
     * Get the users by role
     *
     * @return array
     */
    public function getUsersByRole(): array
    {
        return User::with('roles')
            ->get()
            ->groupBy(fn ($user) => $user->roles->first()?->name ?? 'No Role')
            ->map->count()
            ->toArray();
    }

    /**
     * Users split into providers, seekers and dashboard users (admins and
     * every other dashboard role).
     */
    public function getUsersByType(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $byRole = fn (string $name) => User::whereHas('roles', fn ($q) => $q->where('name', $name))->count();
        $admins = User::whereHas('roles', fn ($q) => $q->where('allowed_user', false))->count();

        return $cached = [
            'providers' => $byRole('provider'),
            'seekers' => $byRole('seeker'),
            'admins' => $admins,
        ];
    }

    /**
     * Disputes: orders (from services and from projects) that were ever disputed.
     * A resolved dispute keeps disputed_at, so it still counts in `total`.
     */
    public function getDisputes(): array
    {
        $disputed = fn () => Order::query()->where(function ($q) {
            $q->whereNotNull('disputed_at')
                ->orWhere('status', \App\Enums\OrderStatusEnum::DISPUTED->value);
        });

        $open = (clone $disputed())->where('status', \App\Enums\OrderStatusEnum::DISPUTED->value)->count();
        $total = $disputed()->count();

        return [
            'total' => $total,
            'open' => $open,
            'resolved' => $total - $open,
            'from_services' => $disputed()->where('orderable_type', \App\Models\ServicePackage::class)->count(),
            'from_projects' => $disputed()->where('orderable_type', \App\Models\Project::class)->count(),
            'resolved_by_status' => $disputed()
                ->where('status', '!=', \App\Enums\OrderStatusEnum::DISPUTED->value)
                ->select('status', DB::raw('count(*) as total'))
                ->groupBy('status')
                ->pluck('total', 'status'),
        ];
    }

    /**
     * Get the total orders
     *
     * @return mixed
     */
    private function getTotalOrders(): mixed
    {
        return Order::count();
    }

    /**
     * Get orders by status
     *
     * @return mixed
     */
    private function getOrdersByStatus(): mixed
    {
        return Order::select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');
    }

    /**
     * Get the total revenue
     *
     * @return mixed
     */
    private function getTotalRevenue(): mixed
    {
        $serviceRevenue = $this->adminServiceService->getRevenue();
        $projectRevenue = $this->adminProjectService->getRevenue();

        return $serviceRevenue + $projectRevenue;
    }

    /**
     * Get the average order value
     *
     * @return mixed
     */
    private function getAverageOrderValue(): mixed
    {
        return Order::avg('price');
    }

    /**
     * Get average customer satisfied
     *
     * @return mixed
     */
    private function getAverageCustomerSatisfaction(): mixed
    {
        return Rate::avg('rate');
    }

    /**
     * Get revenue last year
     *
     * @return mixed
     */
    private function getRevenueLastYear(): mixed
    {
        return Commission::selectRaw('MONTH(created_at) as month, SUM(amount) as total')
            ->where('amount', '>', 0)
            ->whereYear('created_at', now()->subYear()->year)
            ->groupByRaw('MONTH(created_at)')
            ->pluck('total', 'month');
    }

    /**
     * Get the user growth
     *
     * @return mixed
     */
    private function getUserGrowth(): mixed
    {
        return User::selectRaw('MONTH(created_at) as month, COUNT(*) as total')
            ->whereYear('created_at', now()->year)
            ->groupByRaw('MONTH(created_at)')
            ->pluck('total', 'month');
    }

    /**
     * Get monthly refunds
     *
     * @return mixed
     */
    private function getMonthlyRefunds(): mixed
    {
        return Refund::selectRaw('MONTH(created_at) as month, SUM(amount) as total')
            ->whereYear('created_at', now()->year)
            ->groupByRaw('MONTH(created_at)')
            ->pluck('total', 'month');
    }
}
