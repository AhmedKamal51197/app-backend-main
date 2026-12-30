<?php

namespace App\Services\Notification;

use App\Enums\NotificationReferenceEnum as Ref;
use InvalidArgumentException;

/**
 * Every user-facing notification event: who receives it, what it points to and
 * its Arabic/English title and body. Placeholders (:project, :order, :service,
 * :amount, :name, :reason) are filled from the variables passed to the notifier.
 * When a :reason is given it is appended to the body.
 */
class NotificationCatalog
{
    public const EVENTS = [
        // ---- Projects (client) ----
        'project_approved' => [
            'role' => 'client', 'reference' => Ref::PROJECT,
            'ar' => ['تمت الموافقة على مشروعك', 'تمت الموافقة على مشروع «:project» وأصبح متاحًا لاستقبال العروض من المستقلين.'],
            'en' => ['Your project has been approved', 'Your project ":project" is now open for proposals.'],
        ],
        'project_rejected' => [
            'role' => 'client', 'reference' => Ref::PROJECT,
            'ar' => ['تم رفض مشروعك', 'لم تتم الموافقة على مشروع «:project».'],
            'en' => ['Your project was not approved', 'Your project ":project" was not approved.'],
        ],
        'project_cancellation_approved' => [
            'role' => 'client', 'reference' => Ref::PROJECT,
            'ar' => ['تم إلغاء المشروع', 'وافقت الإدارة على إلغاء مشروع «:project».'],
            'en' => ['Project cancelled', 'The cancellation of your project ":project" has been approved.'],
        ],
        'project_cancellation_rejected' => [
            'role' => 'client', 'reference' => Ref::PROJECT,
            'ar' => ['تم رفض طلب إلغاء المشروع', 'رفضت الإدارة طلب إلغاء مشروع «:project»، والمشروع ما زال قائمًا.'],
            'en' => ['Project cancellation declined', 'The request to cancel your project ":project" was declined. The project is still active.'],
        ],

        // ---- Proposals ----
        'proposal_received' => [
            'role' => 'client', 'reference' => Ref::PROJECT,
            'ar' => ['عرض جديد على مشروعك', 'قدّم :name عرضًا جديدًا على مشروع «:project» بقيمة :amount ر.س.'],
            'en' => ['New proposal on your project', ':name submitted a proposal of SAR :amount on your project ":project".'],
        ],
        'proposal_accepted' => [
            'role' => 'freelancer', 'reference' => Ref::PROJECT,
            'ar' => ['تم قبول عرضك', 'اختار العميل عرضك على مشروع «:project». سيبدأ الطلب بعد إتمام العميل للدفع.'],
            'en' => ['Your proposal was accepted', 'The client chose your proposal on ":project". The order starts once the client completes payment.'],
        ],
        'proposal_rejected' => [
            'role' => 'freelancer', 'reference' => Ref::PROJECT,
            'ar' => ['لم يتم اختيار عرضك', 'اختار العميل عرضًا آخر لمشروع «:project».'],
            'en' => ['Your proposal was not selected', 'The client chose another proposal for ":project".'],
        ],

        // ---- Services (freelancer) ----
        'service_hidden' => [
            'role' => 'freelancer', 'reference' => Ref::SERVICE,
            'ar' => ['تم إخفاء خدمتك', 'أخفت الإدارة خدمة «:service»، ولم تعد ظاهرة للعملاء.'],
            'en' => ['Your service was hidden', 'The admin hid your service ":service". Clients no longer see it.'],
        ],
        'portfolio_approved' => [
            'role' => 'freelancer', 'reference' => Ref::SYSTEM,
            'ar' => ['تمت الموافقة على عملك', 'تمت الموافقة على العمل «:portfolio» وأصبح ظاهرًا للجميع.'],
            'en' => ['Your work has been approved', 'Your work ":portfolio" is now visible to everyone.'],
        ],
        'portfolio_rejected' => [
            'role' => 'freelancer', 'reference' => Ref::SYSTEM,
            'ar' => ['لم تتم الموافقة على عملك', 'لم تتم الموافقة على العمل «:portfolio». يمكنك تعديله وسيُراجع مرة أخرى.'],
            'en' => ['Your work was not approved', 'Your work ":portfolio" was not approved. Edit it and it will be reviewed again.'],
        ],
        'portfolio_hidden' => [
            'role' => 'freelancer', 'reference' => Ref::SYSTEM,
            'ar' => ['تم إخفاء عملك', 'أخفت الإدارة العمل «:portfolio»، ولم يعد ظاهرًا للآخرين.'],
            'en' => ['Your work was hidden', 'The admin hid your work ":portfolio". Others no longer see it.'],
        ],
        'service_approved' => [
            'role' => 'freelancer', 'reference' => Ref::SERVICE,
            'ar' => ['تمت الموافقة على خدمتك', 'تمت الموافقة على خدمة «:service» وأصبحت ظاهرة للعملاء.'],
            'en' => ['Your service has been approved', 'Your service ":service" is now visible to clients.'],
        ],
        'service_rejected' => [
            'role' => 'freelancer', 'reference' => Ref::SERVICE,
            'ar' => ['تم رفض خدمتك', 'لم تتم الموافقة على خدمة «:service».'],
            'en' => ['Your service was not approved', 'Your service ":service" was not approved.'],
        ],

        // ---- Orders ----
        'order_placed' => [
            'role' => 'client', 'reference' => Ref::ORDER,
            'ar' => ['تم الدفع بنجاح', 'تم دفع :amount ر.س وإرسال طلبك «:title» إلى المستقل بانتظار قبوله.'],
            'en' => ['Payment successful', 'You paid SAR :amount and your order ":title" was sent to the freelancer for acceptance.'],
        ],
        'order_received' => [
            'role' => 'freelancer', 'reference' => Ref::ORDER,
            'ar' => ['طلب جديد', 'وصلك طلب جديد «:title» من :name. راجعه واقبله للبدء.'],
            'en' => ['New order', 'You received a new order ":title" from :name. Review and accept it to start.'],
        ],
        // a paid service starts without waiting for the freelancer
        'service_order_placed' => [
            'role' => 'client', 'reference' => Ref::ORDER,
            'ar' => ['تم الدفع وبدأ طلبك', 'تم دفع :amount ر.س، وطلبك «:title» صار نشطًا عند المستقل.'],
            'en' => ['Payment successful, your order is active', 'You paid SAR :amount and your order ":title" is now active with the freelancer.'],
        ],
        'service_order_received' => [
            'role' => 'freelancer', 'reference' => Ref::ORDER,
            'ar' => ['طلب جديد', 'اشترى :name خدمتك «:title». الطلب نشط الآن، ابدأ التنفيذ.'],
            'en' => ['New order', ':name bought your service ":title". The order is active now, you can start working.'],
        ],
        'project_order_placed' => [
            'role' => 'client', 'reference' => Ref::ORDER,
            'ar' => ['تم الدفع وبدأ مشروعك', 'تم دفع :amount ر.س، ومشروعك «:title» صار نشطًا عند المستقل.'],
            'en' => ['Payment successful, your project is active', 'You paid SAR :amount and your project ":title" is now active with the freelancer.'],
        ],
        'project_order_received' => [
            'role' => 'freelancer', 'reference' => Ref::ORDER,
            'ar' => ['بدأ المشروع', 'دفع :name قيمة المشروع «:title». المشروع نشط الآن، ابدأ التنفيذ.'],
            'en' => ['The project has started', ':name paid for the project ":title". It is active now, you can start working.'],
        ],
        'order_accepted' => [
            'role' => 'client', 'reference' => Ref::ORDER,
            'ar' => ['بدأ العمل على طلبك', 'قبل المستقل طلبك «:title» وبدأ العمل عليه.'],
            'en' => ['Your order has started', 'The freelancer accepted your order ":title" and started working on it.'],
        ],
        'order_declined' => [
            'role' => 'client', 'reference' => Ref::ORDER,
            'ar' => ['اعتذر المستقل عن طلبك', 'اعتذر المستقل عن تنفيذ طلبك «:title»، وتم رفع طلب استرداد المبلغ.'],
            'en' => ['The freelancer declined your order', 'The freelancer declined your order ":title". A refund request has been opened.'],
        ],
        'delivery_submitted' => [
            'role' => 'client', 'reference' => Ref::ORDER,
            'ar' => ['تم تسليم طلبك', 'سلّم المستقل طلبك «:title». راجع التسليم واستلمه أو اطلب تعديلًا.'],
            'en' => ['Your order was delivered', 'The freelancer delivered ":title". Review it, then accept it or request a revision.'],
        ],
        'revision_requested' => [
            'role' => 'freelancer', 'reference' => Ref::ORDER,
            'ar' => ['طلب تعديل', 'طلب العميل تعديلًا على الطلب «:title».'],
            'en' => ['Revision requested', 'The client requested a revision on ":title".'],
        ],
        'order_completed_client' => [
            'role' => 'client', 'reference' => Ref::ORDER,
            'ar' => ['اكتمل طلبك', 'تم استلام الطلب «:title» وإغلاقه. لا تنسَ تقييم المستقل.'],
            'en' => ['Order completed', 'You accepted the delivery of ":title". Don\'t forget to rate the freelancer.'],
        ],
        'order_completed_freelancer' => [
            'role' => 'freelancer', 'reference' => Ref::ORDER,
            'ar' => ['تم استلام عملك وإضافة أرباحك', 'استلم العميل الطلب «:title»، وأُضيف :amount ر.س إلى محفظتك.'],
            'en' => ['Delivery accepted and earnings credited', 'The client accepted ":title" and SAR :amount was credited to your wallet.'],
        ],
        'order_renewed' => [
            'role' => 'both', 'reference' => Ref::ORDER,
            'ar' => ['تم تجديد الطلب', 'تم تجديد الطلب «:title».'],
            'en' => ['Order renewed', 'The order ":title" has been renewed.'],
        ],
        'order_rated' => [
            'role' => 'both', 'reference' => Ref::ORDER,
            'ar' => ['تقييم جديد', 'قيّمك :name على الطلب «:title».'],
            'en' => ['New rating', ':name rated you on ":title".'],
        ],

        // ---- Cancellations and disputes (both parties) ----
        'cancellation_requested' => [
            'role' => 'both', 'reference' => Ref::ORDER,
            'ar' => ['طلب إلغاء على طلبك', 'طلب :name إلغاء الطلب «:title»، والطلب الآن بانتظار قرار الإدارة.'],
            'en' => ['Cancellation requested', ':name requested to cancel ":title". The order is awaiting the admin\'s decision.'],
        ],
        'cancellation_request_sent' => [
            'role' => 'both', 'reference' => Ref::ORDER,
            'ar' => ['تم إرسال طلب الإلغاء', 'أرسلنا طلب إلغاء الطلب «:title» إلى الإدارة، وسنبلغك بالقرار.'],
            'en' => ['Cancellation request sent', 'Your request to cancel ":title" was sent to the admin. We\'ll let you know the decision.'],
        ],
        'cancellation_approved' => [
            'role' => 'both', 'reference' => Ref::ORDER,
            'ar' => ['تمت الموافقة على الإلغاء', 'وافقت الإدارة على إلغاء الطلب «:title».'],
            'en' => ['Cancellation approved', 'The cancellation of ":title" has been approved.'],
        ],
        'cancellation_rejected' => [
            'role' => 'both', 'reference' => Ref::ORDER,
            'ar' => ['تم رفض طلب الإلغاء', 'رفضت الإدارة طلب إلغاء الطلب «:title»، وعاد الطلب قيد التنفيذ.'],
            'en' => ['Cancellation declined', 'The request to cancel ":title" was declined. The order is in progress again.'],
        ],
        'order_cancelled_by_freelancer' => [
            'role' => 'client', 'reference' => Ref::ORDER,
            'ar' => ['ألغى المستقل الطلب', 'ألغى المستقل الطلب «:title»، وسيُعاد إليك المبلغ كاملًا: :amount ر.س.'],
            'en' => ['The freelancer cancelled the order', 'The freelancer cancelled ":title". You will get the full amount back: SAR :amount.'],
        ],
        'order_cancelled_by_you' => [
            'role' => 'freelancer', 'reference' => Ref::ORDER,
            'ar' => ['ألغيت الطلب', 'تم إلغاء الطلب «:title» بناءً على طلبك.'],
            'en' => ['You cancelled the order', 'The order ":title" was cancelled as you asked.'],
        ],
        'order_cancelled' => [
            'role' => 'both', 'reference' => Ref::ORDER,
            'ar' => ['تم إلغاء الطلب', 'ألغت الإدارة الطلب «:title».'],
            'en' => ['Order cancelled', 'The order ":title" was cancelled by the admin.'],
        ],
        'order_refunded_client' => [
            'role' => 'client', 'reference' => Ref::ORDER,
            'ar' => ['تم استرداد مبلغ الطلب', 'تم استرداد :amount ر.س عن الطلب «:title».'],
            'en' => ['Order refunded', 'SAR :amount was refunded for ":title".'],
        ],
        'order_refunded_freelancer' => [
            'role' => 'freelancer', 'reference' => Ref::ORDER,
            'ar' => ['تم إلغاء الطلب واسترداد المبلغ للعميل', 'ألغت الإدارة الطلب «:title» وأعادت المبلغ إلى العميل.'],
            'en' => ['Order refunded to the client', 'The admin cancelled ":title" and refunded the client.'],
        ],
        'dispute_opened' => [
            'role' => 'both', 'reference' => Ref::ORDER,
            'ar' => ['نزاع على طلبك', 'فتح :name نزاعًا على الطلب «:title»، وستراجعه الإدارة.'],
            'en' => ['Dispute opened', ':name opened a dispute on ":title". The admin will review it.'],
        ],
        'dispute_submitted' => [
            'role' => 'both', 'reference' => Ref::ORDER,
            'ar' => ['تم فتح النزاع', 'استلمت الإدارة نزاعك على الطلب «:title»، وسنبلغك بالقرار.'],
            'en' => ['Dispute submitted', 'The admin received your dispute on ":title". We\'ll let you know the decision.'],
        ],

        // ---- Custom offers ----
        'offer_received' => [
            'role' => 'client', 'reference' => Ref::CHAT,
            'ar' => ['عرض خاص جديد', 'أرسل لك :name عرضًا خاصًا بقيمة :amount ر.س.'],
            'en' => ['New custom offer', ':name sent you a custom offer of SAR :amount.'],
        ],

        // ---- Money ----
        'wallet_topup' => [
            'role' => 'both', 'reference' => Ref::WALLET,
            'ar' => ['تم شحن محفظتك', 'أُضيف :amount ر.س إلى رصيد محفظتك.'],
            'en' => ['Wallet topped up', 'SAR :amount was added to your wallet balance.'],
        ],
        'wallet_topup_failed' => [
            'role' => 'both', 'reference' => Ref::WALLET,
            'ar' => ['لم يتم شحن محفظتك', 'رُفضت عملية شحن المحفظة بمبلغ :amount ر.س، ولم يُضف شيء إلى رصيدك.'],
            'en' => ['Wallet top-up failed', 'Your wallet top-up of SAR :amount was declined. Nothing was added to your balance.'],
        ],
        'refund_approved' => [
            'role' => 'client', 'reference' => Ref::ORDER,
            'ar' => ['تمت الموافقة على الاسترداد', 'تمت الموافقة على استرداد :amount ر.س عن الطلب «:title».'],
            'en' => ['Refund approved', 'A refund of SAR :amount for ":title" has been approved.'],
        ],
        'refund_rejected' => [
            'role' => 'client', 'reference' => Ref::ORDER,
            'ar' => ['تم رفض طلب الاسترداد', 'تم رفض طلب استرداد :amount ر.س عن الطلب «:title».'],
            'en' => ['Refund declined', 'The refund request of SAR :amount for ":title" was declined.'],
        ],
        'withdrawal_approved' => [
            'role' => 'freelancer', 'reference' => Ref::WITHDRAWAL,
            'ar' => ['تمت الموافقة على طلب السحب', 'تمت الموافقة على سحب :amount ر.س وسيتم تحويله إلى حسابك.'],
            'en' => ['Withdrawal approved', 'Your withdrawal of SAR :amount was approved and will be transferred to your account.'],
        ],
        'withdrawal_rejected' => [
            'role' => 'freelancer', 'reference' => Ref::WITHDRAWAL,
            'ar' => ['تم رفض طلب السحب', 'تم رفض سحب :amount ر.س، وأُعيد المبلغ إلى محفظتك.'],
            'en' => ['Withdrawal declined', 'Your withdrawal of SAR :amount was declined and the amount was returned to your wallet.'],
        ],

        // ---- Account ----
        'user_banned' => [
            'role' => 'both', 'reference' => Ref::SYSTEM,
            'ar' => ['تم حظر حسابك', 'حظرت الإدارة حسابك، المدة: :duration. تبقى محفظتك وطلباتك النشطة متاحة لك.'],
            'en' => ['Your account is banned', 'The admin banned your account. Duration: :duration. Your wallet and active orders stay available.'],
        ],
        'user_unbanned' => [
            'role' => 'both', 'reference' => Ref::SYSTEM,
            'ar' => ['تم رفع الحظر عن حسابك', 'يمكنك الآن استخدام حسابك بشكل كامل.'],
            'en' => ['Your account is no longer banned', 'You can use your whole account again.'],
        ],
        'kyc_approved' => [
            'role' => 'both', 'reference' => Ref::KYC,
            'ar' => ['تم توثيق حسابك', 'تمت الموافقة على طلب توثيق هويتك، وأصبح حسابك موثّقًا.'],
            'en' => ['Your account is verified', 'Your identity verification was approved.'],
        ],
        'kyc_rejected' => [
            'role' => 'both', 'reference' => Ref::KYC,
            'ar' => ['تم رفض طلب التوثيق', 'لم تتم الموافقة على طلب توثيق هويتك. يمكنك إرسال الطلب مرة أخرى.'],
            'en' => ['Verification declined', 'Your identity verification was declined. You can submit it again.'],
        ],
        'support_reply' => [
            'role' => 'both', 'reference' => Ref::SUPPORT,
            'ar' => ['رد جديد من الدعم', 'ردّ فريق الدعم على بلاغك: «:message»'],
            'en' => ['New reply from support', 'Support replied to your ticket: ":message"'],
        ],

        'test' => [
            'role' => 'both', 'reference' => Ref::SYSTEM,
            'ar' => ['إشعار تجريبي', 'هذا إشعار تجريبي من معاون للتأكد من وصول الإشعارات.'],
            'en' => ['Test notification', 'This is a test notification from Moawen.'],
        ],
    ];

    private const REASON = [
        'ar' => "\nالسبب: :reason",
        'en' => "\nReason: :reason",
    ];

    public const ACTION = [
        'ar' => 'فتح معاون',
        'en' => 'Open Moawen',
    ];

    /**
     * @return array{title: string, body: string, role: string, reference: Ref}
     */
    public static function render(string $type, string $locale, array $vars = []): array
    {
        $event = self::EVENTS[$type] ?? throw new InvalidArgumentException("Unknown notification type [$type].");
        $locale = in_array($locale, ['ar', 'en'], true) ? $locale : 'ar';

        [$title, $body] = $event[$locale];

        $reason = trim((string) ($vars['reason'] ?? ''));
        if ($reason !== '') {
            $body .= self::REASON[$locale];
        }

        return [
            'title' => self::fill($title, $vars),
            'body' => self::fill($body, $vars),
            'role' => $event['role'],
            'reference' => $event['reference'],
        ];
    }

    private static function fill(string $text, array $vars): string
    {
        $replace = [];
        foreach ($vars as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $value = (string) $value;
                if ($key === 'amount' && is_numeric($value)) {
                    $value = rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
                }
                if ($key === 'message' && mb_strlen($value) > 140) {
                    $value = mb_substr($value, 0, 140) . '…';
                }
                $replace[':' . $key] = $value;
            }
        }

        // longest keys first so :name never eats part of :names
        uksort($replace, fn ($a, $b) => strlen($b) <=> strlen($a));

        return strtr($text, $replace);
    }
}
