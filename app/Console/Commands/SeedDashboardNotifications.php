<?php

namespace App\Console\Commands;

use App\Enums\OrderStatusEnum;
use App\Models\DashboardNotification;
use App\Models\Kyc;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Models\Project;
use App\Models\RefundRequest;
use App\Models\Report;
use App\Models\Service;
use App\Models\Skill;
use App\Observers\DashboardNotificationObserver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Sample "latest alerts" for building/testing the dashboard, in the real format:
 * the same Arabic texts the platform writes, each pointing (target) to a real record,
 * so every card can be opened. Run with --clean to delete exactly the alerts it created.
 */
class SeedDashboardNotifications extends Command
{
    protected $signature = 'notifications:seed-dashboard
                            {--per-type=2 : How many records of each kind to use}
                            {--clean : Delete the alerts created by earlier runs of this command}
                            {--force : Allow running on production}';

    protected $description = 'Create sample dashboard alerts (real format, linked to real records); --clean removes them';

    private const LOG = 'seeded-dashboard-alerts.json';

    public function handle(): int
    {
        if (app()->isProduction() && !$this->option('force')) {
            $this->error('Production: add --force (the alerts point to real records; remove them later with --clean --force).');

            return self::FAILURE;
        }

        $ids = json_decode(Storage::disk('local')->get(self::LOG) ?? '[]', true) ?: [];

        if ($this->option('clean')) {
            $deleted = DashboardNotification::query()->whereIn('id', $ids)->delete();
            Storage::disk('local')->delete(self::LOG);
            $this->info("Deleted {$deleted} seeded alerts.");

            return self::SUCCESS;
        }

        $per = max(1, (int) $this->option('per-type'));
        $before = (int) DashboardNotification::query()->max('id');
        $observer = new DashboardNotificationObserver();

        // new records waiting for the admin
        $sources = [
            Project::query()->with('user'),
            Service::query()->where('custom_offer', false)->with('user'),
            Order::query()->with(['seeker', 'provider']),
            RefundRequest::query(),
            PaymentRequest::query()->with('user'),
            Report::query()->with('user'),
            Kyc::query()->with('user'),
            Skill::query()->with(['suggestedBy', 'category'])->whereNotNull('suggested_by'),
        ];
        foreach ($sources as $query) {
            foreach ($query->latest('id')->take($per)->get() as $model) {
                if ($model instanceof Skill && !$model->isPending()) {
                    continue;
                }
                $observer->created($model);
            }
        }

        // cancel requests and disputes (orders whose status changed)
        foreach ([OrderStatusEnum::CANCEL_PENDING, OrderStatusEnum::DISPUTED] as $status) {
            foreach (Order::query()->with(['seeker', 'provider', 'orderable'])->latest('id')->take($per)->get() as $order) {
                // in-memory only: the order itself is not changed
                $order->setAttribute('status', $status->value);
                $order->setAttribute('cancelled_by', $order->cancelled_by ?? 'seeker');
                $this->markChanged($order, 'status');
                $observer->updated($order);
            }
        }

        $new = DashboardNotification::query()->where('id', '>', $before)->pluck('id')->all();

        // a mix of read / unread / resolved, so every card state can be seen
        foreach ($new as $i => $id) {
            DashboardNotification::query()->whereKey($id)->update([
                'is_seen' => $i % 3 === 0,
                'resolved' => $i % 5 === 0,
                'created_at' => now()->subMinutes(count($new) - $i),
            ]);
        }

        Storage::disk('local')->put(self::LOG, json_encode(array_values(array_merge($ids, $new))));
        $this->info(count($new) . ' dashboard alerts created (remove them with: php artisan notifications:seed-dashboard --clean)');

        return self::SUCCESS;
    }

    /**
     * Make $model->wasChanged($key) true without saving anything.
     */
    private function markChanged($model, string $key): void
    {
        (function () use ($key) {
            $this->changes = [$key => $this->attributes[$key]];
        })->call($model);
    }
}
