<?php

namespace App\Observers;

use App\Enums\DashboardNotificationTypeEnum;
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
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

/**
 * Creates the admin dashboard notifications (in Arabic) for the events the
 * admin has to act on: new projects/services to review, orders, cancel
 * requests, disputes, refunds, withdrawals, reports and KYC requests.
 */
class DashboardNotificationObserver
{
    /**
     * The record the current alert is about.
     */
    private ?Model $subject = null;

    /**
     * A record was created
     *
     * @param Model $model
     *
     * @return void
     */
    public function created(Model $model): void
    {
        $this->subject = $model;

        match (true) {
            $model instanceof Project => $this->notify(
                'مشروع جديد بانتظار المراجعة',
                'أضاف ' . $this->userName($model->user) . ' مشروع «' . $model->title . '» ويحتاج إلى اعتماد.'
            ),
            $model instanceof Service => $model->custom_offer ? null : $this->notify(
                'خدمة جديدة بانتظار المراجعة',
                'أضاف ' . $this->userName($model->user) . ' خدمة «' . $model->title . '» وتحتاج إلى اعتماد.'
            ),
            $model instanceof \App\Models\Portfolio => $model->is_approved ? null : $this->notify(
                'عمل جديد بانتظار المراجعة',
                'أضاف ' . $this->userName($model->user) . ' العمل «' . $model->title . '» ويحتاج إلى اعتماد.'
            ),
            $model instanceof Order => $this->notify(
                'طلب جديد',
                'طلب جديد من ' . $this->userName($model->seeker) . ' إلى ' . $this->userName($model->provider)
                . ' بقيمة ' . $this->money($model->price) . '.'
            ),
            $model instanceof RefundRequest => $this->notify(
                'طلب استرداد جديد',
                'تم إنشاء طلب استرداد بقيمة ' . $this->money($model->amount) . ' ويحتاج إلى مراجعة.'
            ),
            $model instanceof PaymentRequest => $this->notify(
                'طلب سحب جديد',
                'طلب ' . $this->userName($model->user) . ' سحب ' . $this->money($model->amount) . '.'
            ),
            $model instanceof Report => $this->notify(
                'بلاغ جديد',
                'أرسل ' . $this->userName($model->user) . ' بلاغًا: «' . $model->title . '».',
                DashboardNotificationTypeEnum::DISPUTE
            ),
            $model instanceof Skill => !$model->isPending() ? null : $this->notify(
                'كلمة مفتاحية جديدة بانتظار المراجعة',
                'اقترح ' . $this->userName($model->suggestedBy) . ' الكلمة «' . $model->title_ar . '» في تصنيف «'
                . ($model->category?->title_ar ?? '') . '».'
            ),
            $model instanceof Kyc => $this->notify(
                'طلب توثيق هوية جديد',
                'أرسل ' . $this->userName($model->user) . ' طلب توثيق الهوية ويحتاج إلى مراجعة.'
            ),
            default => null,
        };
    }

    /**
     * A record was updated: only order cancel requests and disputes matter here
     *
     * @param Model $model
     *
     * @return void
     */
    public function updated(Model $model): void
    {
        // Edited by its owner after an approval: hidden from clients until it is reviewed again.
        if (($model instanceof Service || $model instanceof \App\Models\Portfolio)
            && $model->wasChanged('is_approved') && !$model->is_approved && !$model->rejected_at
            && (int) auth()->id() === (int) $model->user_id) {
            $this->subject = $model;
            $isService = $model instanceof Service;
            $this->notify(
                $isService ? 'خدمة معدلة بانتظار المراجعة' : 'عمل معدل بانتظار المراجعة',
                'عدّل ' . $this->userName($model->user) . ($isService ? ' خدمة «' : ' العمل «') . $model->title . '» ويحتاج التعديل إلى اعتماد.'
            );

            return;
        }

        if (!$model instanceof Order || !$model->wasChanged('status')) {
            return;
        }

        $this->subject = $model;

        $details = 'الطلب بين ' . $this->userName($model->seeker) . ' و ' . $this->userName($model->provider)
            . ' بقيمة ' . $this->money($model->price) . '.';

        if ($model->status === OrderStatusEnum::CANCEL_PENDING->value) {
            $byFreelancer = $model->cancelled_by === 'provider';
            $requester = ($byFreelancer ? 'المستقل ' . $this->userName($model->provider) : 'العميل ' . $this->userName($model->seeker));
            $title = $model->orderable instanceof \App\Models\Project ? 'طلب إلغاء مشروع' : 'طلب إلغاء طلب';
            $reason = $model->cancellation_reason ? ' السبب: «' . $model->cancellation_reason . '».' : '';
            $this->notify($title, 'طلب ' . $requester . ' إلغاء ' . $details . ' بانتظار قرار الإدارة.' . $reason, DashboardNotificationTypeEnum::DISPUTE);
        } elseif ($model->status === OrderStatusEnum::DISPUTED->value) {
            $this->notify('نزاع جديد على طلب', 'تم فتح نزاع على ' . $details, DashboardNotificationTypeEnum::DISPUTE);
        }
    }

    /**
     * Store the notification; never let it break the action that triggered it
     *
     * @param string $title
     * @param string $details
     * @param DashboardNotificationTypeEnum $type
     *
     * @return void
     */
    private function notify(string $title, string $details, DashboardNotificationTypeEnum $type = DashboardNotificationTypeEnum::NORMAL): void
    {
        try {
            DashboardNotification::create([
                'title' => $title,
                'details' => $details,
                'type' => $type->value,
                // the record the alert is about, so the dashboard card can open it
                'target_type' => $this->subject ? Str::snake(class_basename($this->subject)) : null,
                'target_id' => $this->subject ? (string) ($this->subject->getAttribute('uuid') ?? $this->subject->getKey()) : null,
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @param mixed $user
     *
     * @return string
     */
    private function userName(mixed $user): string
    {
        return $user?->name ?? 'مستخدم';
    }

    /**
     * @param mixed $amount
     *
     * @return string
     */
    private function money(mixed $amount): string
    {
        return number_format((float) $amount, 2) . ' ريال';
    }
}
