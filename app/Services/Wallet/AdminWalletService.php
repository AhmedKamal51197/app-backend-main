<?php

namespace App\Services\Wallet;

use App\Models\PaymentGateway\PaymentGatewayCheckout;
use App\Services\Payment\TapService;
use Illuminate\Support\Facades\DB;
use App\Models\PaymentRequest;
use App\Models\RefundRequest;
use App\Models\Setting;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * A class defines the Admin Wallet service
 */
class AdminWalletService
{
    /**
     * Get wallet analytics, user wallets, and financial flow
     *
     * @param array $data
     *
     * @return array
     */
    public function index(array $data): array
    {
        return [
            'analytics' => $this->getAnalytics(),
            'user_wallets' => $this->getUserWallets($data['user_wallets_limit'], $data['user_wallets_page'], $data['user_role'] ?? 'seeker'),
            'deposits' => $this->getDeposits($data['deposits_limit'], $data['deposits_page'], $data['deposit_status'] ?? null),
            'withdrawals' => $this->getWithdrawals($data['withdrawals_limit'], $data['withdrawals_page'], $data['withdrawal_status']),
            'refunds' => $this->getRefunds($data['refunds_limit'] ?? Setting::PAGE_RESULT_LIMIT, $data['refunds_page'] ?? Setting::PAGE, $data['refund_status'] ?? null),
        ];
    }

    /**
     * Get wallet analytics
     *
     * @return array
     */
    public function getAnalytics(): array
    {
        $seekersBalance = Wallet::whereHas('user', function ($query) {
            // clients who are freelancers too are counted once, with the freelancers
            $query->role('seeker')->whereDoesntHave('roles', fn ($q) => $q->where('name', 'provider'));
        })->sum('balance');

        $providersBalance = Wallet::whereHas('user', function ($query) {
            $query->role('provider');
        })->sum('balance');

        // Total Withdrawals
        $totalWithdrawals = PaymentRequest::where('status', 'approved')
            ->sum('amount');

        // Pending Withdrawals
        $pendingWithdrawals = PaymentRequest::where('status', 'pending')
            ->sum('amount');

        return [
            'seekers_balance' => round($seekersBalance, 2),
            'providers_balance' => round($providersBalance, 2),
            'total_withdrawals' => round($totalWithdrawals, 2),
            'pending_withdrawals' => round($pendingWithdrawals, 2),
        ];
    }

    /**
     * Get user wallets with balances
     *
     * @param int $perPage
     * @param int $page
     * @param string $role
     *
     * @return LengthAwarePaginator
     */
    public function getUserWallets(int $perPage = Setting::PAGE_RESULT_LIMIT, int $page = 1, string $role = 'seeker')
    {
        $users = User::whereHas('roles', function ($query) use ($role) {
                $query->where('name', $role);
            })
            ->orderByDesc('created_at')
            ->paginate($perPage, ['*'], 'page', $page);

        $users->getCollection()->transform(function ($user) use ($role) {
            $user->balance = $user->walletBalance();

            $user->withdraw_balance = $user->paymentRequests()
                ->where('status', 'approved')
                ->sum('amount');

            $user->pending_balance = $user->pendingBalance($role);

            $user->spent_balance = $user->totalSpending();

            return $user;
        });

        return $users;
    }

    /**
     * Deposits: the wallet credits, and the top-ups that are not paid (processing or rejected).
     *
     * @param string|null $status processing | completed | rejected (null = all)
     */
    public function getDeposits(int $perPage = Setting::PAGE_RESULT_LIMIT, int $page = 1, ?string $status = null)
    {
        $credits = Wallet::query()->toBase()->where('credit', '>', 0)
            ->selectRaw("id, 'wallet' as source, created_at");
        $topUps = fn (bool $rejected) => PaymentGatewayCheckout::query()->toBase()
            ->where('payable_type', User::class)
            ->where('is_processed', false)
            ->where(fn ($query) => $rejected ? $this->rejectedTopUp($query) : $query->whereNot(fn ($q) => $this->rejectedTopUp($q)))
            ->selectRaw("id, 'checkout' as source, created_at");

        $rows = match ($status) {
            'completed' => $credits,
            'processing' => $topUps(false),
            'rejected' => $topUps(true),
            default => $credits->unionAll($topUps(false))->unionAll($topUps(true)),
        };

        $deposits = DB::query()->fromSub($rows, 'deposits')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $ids = $deposits->getCollection()->groupBy('source')->map->pluck('id');
        $wallets = Wallet::with(['user', 'referencable'])->findMany($ids['wallet'] ?? [])->keyBy('id');
        $checkouts = PaymentGatewayCheckout::with('user')->findMany($ids['checkout'] ?? [])->keyBy('id');

        return $deposits->through(function ($row) use ($wallets, $checkouts) {
            return $this->describeDeposit($row->source === 'wallet' ? $wallets[$row->id] : $checkouts[$row->id]);
        });
    }

    /** One row of the deposits table, by its id: a wallet credit or an unpaid top-up. */
    public function findDeposit(string $uuid): Wallet|PaymentGatewayCheckout
    {
        $deposit = Wallet::with(['user', 'referencable', 'receipt'])->where('uuid', $uuid)->where('credit', '>', 0)->first()
            ?? PaymentGatewayCheckout::with('user')->where('uuid', $uuid)
                ->where('payable_type', User::class)->where('is_processed', false)->firstOrFail();

        return $this->describeDeposit($deposit);
    }

    /** Adds the balance before and after, and the status. */
    private function describeDeposit(Wallet|PaymentGatewayCheckout $deposit): Wallet|PaymentGatewayCheckout
    {
        $isCredit = $deposit instanceof Wallet;
        $before = (float) Wallet::where('user_id', $deposit->user_id)
            ->when($isCredit,
                fn ($query) => $query->where('id', '<', $deposit->id),
                fn ($query) => $query->where('created_at', '<=', $deposit->created_at))
            ->sum('balance');

        $deposit->balance_before = round($before, 2);
        // an unpaid top-up adds nothing
        $deposit->balance_after = round($before + ($isCredit ? $deposit->credit : 0), 2);
        $deposit->deposit_status = $isCredit ? 'completed'
            : ($this->isRejectedTopUp($deposit) ? 'rejected' : 'processing');

        return $deposit;
    }

    /** Refused by the bank, given up, or never paid (Tap is asked again for 3 days only). */
    private function rejectedTopUp($query)
    {
        return $query->whereIn(DB::raw("UPPER(COALESCE(gateway_status, ''))"), TapService::FAILED_CHARGE_STATUSES)
            ->orWhere('created_at', '<', now()->subDays(3));
    }

    private function isRejectedTopUp(PaymentGatewayCheckout $checkout): bool
    {
        return TapService::isFailedStatus($checkout->gateway_status) || $checkout->created_at->lt(now()->subDays(3));
    }

    /**
     * Get withdrawals (payment requests)
     *
     * @param int $perPage
     * @param int $page
     * @param string|null $status
     *
     * @return LengthAwarePaginator
     */
    public function getWithdrawals(int $perPage = Setting::PAGE_RESULT_LIMIT, int $page = 1, ?string $status = null)
    {
        $query = PaymentRequest::with(['user'])
            ->orderByDesc('created_at');

        if (!empty($status)) {
            $query->where('status', $status);
        }

        $withdrawals = $query->paginate($perPage, ['*'], 'page', $page);

        $withdrawals->getCollection()->transform(function ($request) {
            $request->current_balance = $request->user->walletBalance();

            $withdrawalMethods = [];
            if ($request->user->hasBankAccount()) {
                $withdrawalMethods[] = 'bank_transfer';
            }
            if ($request->user->hasPaypal()) {
                $withdrawalMethods[] = 'paypal';
            }

            $request->withdrawal_methods = $withdrawalMethods;
            return $request;
        });

        return $withdrawals;
    }

    /**
     * Get refund requests (the refund recipient is the order's seeker), shaped
     * like withdrawals for the dashboard financial-flow refunds table.
     *
     * @param int $perPage
     * @param int $page
     * @param string|null $status
     *
     * @return LengthAwarePaginator
     */
    public function getRefunds(int $perPage = Setting::PAGE_RESULT_LIMIT, int $page = 1, ?string $status = null)
    {
        $query = RefundRequest::with(['refundable'])
            ->orderByDesc('created_at');

        if (!empty($status)) {
            $query->where('status', $status);
        }

        $refunds = $query->paginate($perPage, ['*'], 'page', $page);

        $refunds->getCollection()->transform(function ($refund) {
            $recipient = $refund->refundable?->seeker;
            $balance = $recipient ? $recipient->walletBalance() : 0;

            $refund->user = $recipient;
            $refund->current_balance = round($balance, 2);
            // A refund credits the recipient's wallet, so the balance after the
            // refund is the balance before it plus the refund amount.
            $refund->balance_before = round($balance, 2);
            $refund->balance_after = round($balance + ($refund->amount ?? 0), 2);

            return $refund;
        });

        return $refunds;
    }
}

