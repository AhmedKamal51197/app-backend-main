<?php

namespace App\Services\Notifications;

use App\Models\Order;
use App\Models\Project;
use App\Models\User;
use App\Services\Notification\UserNotifier;

/**
 * Order events -> client (seeker) and freelancer (provider) notifications.
 * Every notification goes to the inbox, push and email (see UserNotifier) once
 * the surrounding transaction has committed.
 */
class OrderNotificationService
{
    /**
     * Info for the order
     *
     * @param Order $order
     *
     * @return array
     */
    public function info(Order $order): array
    {
        return [
            'code' => $order->code,
            'name' => $order->orderable->service->title ?? $order->orderable->title ?? '',
        ];
    }

    /**
     * Placeholders shared by every order notification.
     */
    private function vars(Order $order, array $extra = []): array
    {
        return array_merge([
            'title' => $this->info($order)['name'],
            'order' => $order->code,
            'amount' => $order->getAttribute('price'),
        ], $extra);
    }

    /**
     * Routing data for the app.
     */
    private function data(Order $order): array
    {
        $orderable = $order->orderable;

        return array_filter([
            'order_id' => $order->getAttribute('uuid'),
            'project_id' => $orderable instanceof Project ? $orderable->getAttribute('uuid') : null,
            'service_id' => $orderable && !($orderable instanceof Project) ? $orderable->service?->getAttribute('uuid') : null,
        ]);
    }

    private function key(string $event, Order $order, string $suffix = ''): string
    {
        return $event . ':' . $order->getAttribute('uuid') . ($suffix !== '' ? ':' . $suffix : '');
    }

    /**
     * Payment done and the order created: client gets a payment confirmation, the
     * freelancer gets the new order.
     */
    public function newOrder(Order $order, ?float $paidAmount = null): void
    {
        // active at once, nothing to accept
        $prefix = $order->orderable instanceof Project ? 'project_' : 'service_';

        UserNotifier::send($order->seeker, $prefix.'order_placed',
            $this->vars($order, ['amount' => $paidAmount ?? $order->getAttribute('price')]),
            $this->data($order), $this->key('order_placed', $order));

        UserNotifier::send($order->provider, $prefix.'order_received',
            $this->vars($order, ['name' => $order->seeker?->name]),
            $this->data($order), $this->key('order_received', $order));
    }

    /**
     * The freelancer accepted the order.
     */
    public function approved(Order $order): void
    {
        UserNotifier::send($order->seeker, 'order_accepted', $this->vars($order), $this->data($order), $this->key('order_accepted', $order));
    }

    /**
     * The freelancer declined the order.
     */
    public function reject(Order $order): void
    {
        UserNotifier::send($order->seeker, 'order_declined', $this->vars($order), $this->data($order), $this->key('order_declined', $order));
    }

    /**
     * Cancelled by the admin.
     */
    public function cancelled(Order $order): void
    {
        foreach ([$order->seeker, $order->provider] as $user) {
            UserNotifier::send($user, 'order_cancelled', $this->vars($order), $this->data($order), $this->key('order_cancelled', $order));
        }
    }

    /**
     * The freelancer gave the order up: it is cancelled without waiting for the admin.
     */
    public function cancelledByFreelancer(Order $order, ?string $reason = null): void
    {
        UserNotifier::send($order->seeker, 'order_cancelled_by_freelancer',
            $this->vars($order, ['amount' => $order->paidAmount(), 'reason' => $reason]),
            $this->data($order), $this->key('order_cancelled', $order));
        UserNotifier::send($order->provider, 'order_cancelled_by_you', $this->vars($order), $this->data($order), $this->key('order_cancelled', $order));
    }

    /**
     * Refunded by the admin.
     */
    public function refunded(Order $order): void
    {
        UserNotifier::send($order->seeker, 'order_refunded_client', $this->vars($order), $this->data($order), $this->key('order_refunded', $order));
        UserNotifier::send($order->provider, 'order_refunded_freelancer', $this->vars($order), $this->data($order), $this->key('order_refunded', $order));
    }

    /**
     * One party asked to cancel: the requester gets a confirmation, the other party is told.
     */
    public function cancellationRequested(Order $order, ?User $requester = null, ?string $reason = null): void
    {
        [$requester, $other] = $this->split($order, $requester);
        $suffix = (string) now()->timestamp;

        UserNotifier::send($requester, 'cancellation_request_sent', $this->vars($order), $this->data($order), $this->key('cancellation_requested', $order, $suffix));
        UserNotifier::send($other, 'cancellation_requested',
            $this->vars($order, ['name' => $requester?->name, 'reason' => $reason]),
            $this->data($order), $this->key('cancellation_requested', $order, $suffix));
    }

    /**
     * The admin approved / declined a cancellation request.
     */
    public function cancellationDecided(Order $order, bool $approved): void
    {
        $type = $approved ? 'cancellation_approved' : 'cancellation_rejected';
        $suffix = (string) now()->timestamp;

        foreach ([$order->seeker, $order->provider] as $user) {
            UserNotifier::send($user, $type, $this->vars($order), $this->data($order), $this->key($type, $order, $suffix));
        }
    }

    /**
     * One party opened a dispute.
     */
    public function disputed(Order $order, ?User $requester = null, ?string $reason = null): void
    {
        [$requester, $other] = $this->split($order, $requester);
        $suffix = (string) now()->timestamp;

        UserNotifier::send($requester, 'dispute_submitted', $this->vars($order), $this->data($order), $this->key('dispute', $order, $suffix));
        UserNotifier::send($other, 'dispute_opened',
            $this->vars($order, ['name' => $requester?->name, 'reason' => $reason]),
            $this->data($order), $this->key('dispute', $order, $suffix));
    }

    /**
     * Kept for compatibility: completion is announced on release.
     */
    public function complete(Order $order): void
    {
    }

    /**
     * The client accepted the delivery: order completed, freelancer earnings credited.
     */
    public function release(Order $order, ?float $earnings = null): void
    {
        UserNotifier::send($order->seeker, 'order_completed_client', $this->vars($order), $this->data($order), $this->key('order_completed', $order));
        UserNotifier::send($order->provider, 'order_completed_freelancer',
            $this->vars($order, ['amount' => $earnings ?? $order->getAttribute('price')]),
            $this->data($order), $this->key('order_completed', $order));
    }

    /**
     * The freelancer submitted the work for review.
     */
    public function releaseRequested(Order $order): void
    {
        UserNotifier::send($order->seeker, 'delivery_submitted', $this->vars($order), $this->data($order),
            $this->key('delivery_submitted', $order, (string) now()->timestamp));
    }

    /**
     * The order was renewed (paid again).
     */
    public function renew(Order $order): void
    {
        $suffix = (string) now()->timestamp;
        foreach ([$order->seeker, $order->provider] as $user) {
            UserNotifier::send($user, 'order_renewed', $this->vars($order), $this->data($order), $this->key('order_renewed', $order, $suffix));
        }
    }

    /**
     * The client asked for a revision.
     */
    public function revisionRequested(Order $order, ?string $details = null): void
    {
        UserNotifier::send($order->provider, 'revision_requested',
            $this->vars($order, ['reason' => $details]),
            $this->data($order), $this->key('revision_requested', $order, (string) $order->getAttribute('revisions')));
    }

    /**
     * One party rated the other.
     */
    public function rated(Order $order, User $rater): void
    {
        $rated = (int) $rater->getAttribute('id') === (int) $order->getAttribute('seeker_id') ? $order->provider : $order->seeker;

        UserNotifier::send($rated, 'order_rated', $this->vars($order, ['name' => $rater->name]), $this->data($order),
            $this->key('order_rated', $order, (string) $rater->getAttribute('id')));
    }

    /**
     * @return array{0: ?User, 1: ?User} [requester, other party]
     */
    private function split(Order $order, ?User $requester): array
    {
        $requester ??= request()->user();
        $isSeeker = $requester && (int) $requester->getAttribute('id') === (int) $order->getAttribute('seeker_id');

        return $isSeeker ? [$order->seeker, $order->provider] : [$order->provider, $order->seeker];
    }
}
