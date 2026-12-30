<?php

namespace App\Services\Payment;

use App\Models\UserPaymentCard;
use App\Services\Notification\UserNotifier;
use App\Enums\PaymentGatewaysEnum;
use App\Models\Order;
use App\Models\PaymentGateway\PaymentGatewayCheckout;
use App\Models\PaymentGateway\PaymentGatewayTransaction;
use App\Models\Project;
use App\Models\Refund;
use App\Models\ServicePackage;
use App\Models\User;
use App\Services\Order\OrderService;
use App\Services\Order\RenewOrderService;
use App\Services\Wallet\WalletService;
use App\Services\Payment\Tap\TapClient;
use App\Services\Payment\Tap\TapException;
use App\Services\Payment\Tap\TapUnknownReferenceException;
use App\Support\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The service for Tap payments
 *
 * A checkout is only ever marked as paid from a charge fetched from Tap's API
 * with the secret key, never from the browser redirect or a webhook body alone.
 */
class TapService
{
    public const REFUND_PENDING = 'pending';
    public const REFUND_REFUNDED = 'refunded';
    public const REFUND_FAILED = 'failed';
    public const REFUND_FLAGGED = 'flagged';

    private const CHARGE_CAPTURED = 'CAPTURED';

    /** Captured, but the project was already paid or closed: the money goes back to the client. */
    public const CHARGE_REFUND_NEEDED = 'REFUND_NEEDED';

    /** Tap statuses after which a charge will never be paid. */
    public const FAILED_CHARGE_STATUSES = [
        'ABANDONED', 'CANCELLED', 'DECLINED', 'FAILED', 'RESTRICTED', 'TIMEDOUT', 'VOID', 'AMOUNT_MISMATCH',
    ];

    /** The client closed the page or let it expire: nothing was refused, no alert. */
    private const GIVEN_UP_STATUSES = ['ABANDONED', 'CANCELLED', 'TIMEDOUT'];

    private const REFUND_FAILURES = ['CANCELLED', 'DECLINED', 'FAILED', 'REJECTED'];

    /**
     * Load the Tap client
     *
     * @param TapClient $client
     */
    public function __construct(protected TapClient $client)
    {
    }

    /**
     * Create a Tap charge for the checkout
     *
     * @param User $user
     * @param PaymentGatewayCheckout $checkout
     *
     * @return array Same shape as the MyFatoorah checkout so the frontend does not change
     *
     * @throws TapException
     */
    public function checkout(User $user, PaymentGatewayCheckout $checkout): array
    {
        $currency = $this->currency();
        $amountMinor = Money::toMinor($checkout->getAttribute('amount'), $currency);

        // Saved cards: pay with one (card_id) or save the card used now (save_card).
        $savedCard = $this->requestedSavedCard($user);
        $saveCard = !$savedCard && $this->shouldSaveCard($user);

        $payload = [
            'amount' => Money::toFloat($amountMinor, $currency),
            'currency' => $currency,
            'threeDSecure' => true,
            'save_card' => $saveCard,
            'customer_initiated' => true,
            'description' => 'Moawen checkout '.$checkout->getAttribute('uuid'),
            'metadata' => array_filter([
                'checkout_uuid' => $checkout->getAttribute('uuid'),
                'save_card' => $saveCard ? '1' : null,
                'saved_card' => $savedCard?->getAttribute('uuid'),
            ]),
            'reference' => [
                'transaction' => $checkout->getAttribute('uuid'),
                'order' => $checkout->getAttribute('uuid'),
                'idempotent' => $checkout->getAttribute('uuid'),
            ],
            'customer' => $this->customer($user, $saveCard),
            'source' => ['id' => 'src_all'],
            'post' => ['url' => $this->webhookUrl()],
            'redirect' => ['url' => $this->returnUrl()],
        ];

        if ($merchantId = config('tap.merchant_id')) {
            $payload['merchant'] = ['id' => $merchantId];
        }

        if ($savedCard) {
            // A saved card is charged through a fresh single-use token; 3-D Secure
            // stays on, so the customer may still confirm with the bank.
            $token = $this->client->createSavedCardToken($savedCard->tap_customer_id, $savedCard->tap_card_id);
            if (empty($token['id'])) {
                throw new TapException('Tap did not return a token for the saved card.');
            }
            $payload['source'] = ['id' => $token['id']];
            $payload['customer'] = ['id' => $savedCard->tap_customer_id];
            if ($savedCard->payment_agreement_id) {
                $payload['payment_agreement'] = ['id' => $savedCard->payment_agreement_id];
            }
        }

        $charge = $this->client->createCharge($payload);
        $url = data_get($charge, 'transaction.url');

        // A saved card can be captured straight away (no bank confirmation page):
        // fulfil now and send the app to the normal return page.
        if (! empty($charge['id']) && (! is_string($url) || $url === '')
            && strtoupper((string) ($charge['status'] ?? '')) === self::CHARGE_CAPTURED) {
            $checkout->update([
                'gateway_reference' => $charge['id'],
                'gateway_status' => self::CHARGE_CAPTURED,
                'currency' => $currency,
            ]);
            try {
                $this->syncCharge($charge['id']);
            } catch (Throwable $exception) {
                // The card is already charged: don't tell the client it failed (they would pay
                // again). The webhook / tap:sync finishes the order from the saved reference.
                report($exception);
            }
            $url = $this->returnUrl().(str_contains($this->returnUrl(), '?') ? '&' : '?').'tap_id='.rawurlencode($charge['id']);
        }

        if (empty($charge['id']) || ! is_string($url) || $url === '') {
            throw new TapException('Tap did not return a payment page URL.');
        }

        $checkout->update([
            'gateway_reference' => $charge['id'],
            // a captured saved card already has its final status from syncCharge
            ...($checkout->getAttribute('gateway_reference') ? [] : [
                'gateway_status' => strtoupper((string) ($charge['status'] ?? 'INITIATED')),
            ]),
            'currency' => $currency,
        ]);

        return [
            'status' => true,
            'id' => $charge['id'],
            'reference' => $checkout->getAttribute('uuid'),
            'url' => $url,
            // The mobile app reads the payment page from `payment_url`.
            'payment_url' => $url,
        ];
    }

    /**
     * Fetch the charge from Tap and fulfil the checkout exactly once
     *
     * @param string $chargeId
     *
     * @return PaymentGatewayCheckout
     *
     * @throws TapException
     */
    public function syncCharge(string $chargeId): PaymentGatewayCheckout
    {
        $charge = $this->client->retrieveCharge($chargeId);

        return DB::transaction(function () use ($charge, $chargeId) {
            // The row lock serialises the webhook, the redirect and the sync command.
            $checkout = PaymentGatewayCheckout::query()
                ->where('payment_gateway', PaymentGatewaysEnum::TAP->value)
                ->where('gateway_reference', $charge['id'] ?? $chargeId)
                ->lockForUpdate()
                ->first();

            // Our request to Tap may have timed out after the charge was created: find the
            // checkout by the uuid we sent (this payload was fetched from Tap, so it is trusted).
            if (! $checkout && ($uuid = data_get($charge, 'metadata.checkout_uuid'))) {
                $checkout = PaymentGatewayCheckout::query()
                    ->where('payment_gateway', PaymentGatewaysEnum::TAP->value)
                    ->where('uuid', $uuid)
                    ->whereNull('gateway_reference')
                    ->lockForUpdate()
                    ->first();
                $checkout?->setAttribute('gateway_reference', $charge['id'] ?? $chargeId);
                $checkout?->setAttribute('currency', $this->currency());
            }

            if (! $checkout) {
                throw new TapUnknownReferenceException("Unknown Tap charge [{$chargeId}].");
            }

            $status = strtoupper((string) ($charge['status'] ?? 'UNKNOWN'));

            if ($checkout->getAttribute('is_processed')) {
                return $checkout;
            }

            $checkout->setAttribute('gateway_status', $status);

            if ($checkout->payable instanceof User && self::isFailedStatus($status) && !in_array($status, self::GIVEN_UP_STATUSES, true)) {
                UserNotifier::send($checkout->payable, 'wallet_topup_failed', [
                    'amount' => $checkout->getAttribute('amount'),
                    'reason' => self::failureReason($status, $checkout->payable->notificationLocale()),
                ], [], 'wallet_topup_failed:'.$checkout->getAttribute('uuid'));
            }

            if ($status === self::CHARGE_CAPTURED) {
                if (! $this->chargeMatchesCheckout($charge, $checkout)) {
                    $checkout->setAttribute('gateway_status', 'AMOUNT_MISMATCH');
                    $checkout->save();

                    Log::critical('Tap capture does not match the checkout', [
                        'checkout' => $checkout->getAttribute('uuid'),
                        'charge' => $charge['id'] ?? null,
                        'expected' => [$checkout->getAttribute('amount'), $this->checkoutCurrency($checkout)],
                        'received' => [$charge['amount'] ?? null, $charge['currency'] ?? null],
                    ]);

                    return $checkout;
                }

                PaymentGatewayTransaction::create([
                    'transaction_id' => $charge['id'],
                    'transaction_response' => $charge,
                    'amount' => $checkout->getAttribute('amount'),
                    'payment_gateway' => PaymentGatewaysEnum::TAP->value,
                ]);

                if ($checkout->payable instanceof Project
                    && ! app(OrderService::class)->canFulfilProject($checkout, $checkout->payable)) {
                    // Paid twice, or paid after the project was closed: no second order.
                    $checkout->setAttribute('gateway_status', self::CHARGE_REFUND_NEEDED);
                    Log::critical('Tap payment without an order: refund it with tap:refund', [
                        'checkout' => $checkout->getAttribute('uuid'),
                        'charge' => $charge['id'] ?? null,
                        'amount' => $checkout->getAttribute('amount'),
                    ]);
                } else {
                    $this->fulfil($checkout);
                }

                $this->rememberCard($checkout, $charge);

                $checkout->setAttribute('is_processed', true);
                $checkout->setAttribute('paid_at', now());
            }

            $checkout->save();

            return $checkout;
        });
    }

    /**
     * Refund a paid Tap checkout to the customer's card. A null amount refunds the remaining balance.
     *
     * @param PaymentGatewayCheckout $checkout
     * @param float|null $amount
     * @param string $reason
     *
     * @return Refund
     *
     * @throws TapException
     */
    public function refund(PaymentGatewayCheckout $checkout, ?float $amount = null, string $reason = 'requested_by_customer'): Refund
    {
        $refund = DB::transaction(function () use ($checkout, $amount) {
            $checkout = PaymentGatewayCheckout::whereKey($checkout->getKey())->lockForUpdate()->firstOrFail();

            if ($checkout->getAttribute('payment_gateway') !== PaymentGatewaysEnum::TAP->value
                || ! $checkout->getAttribute('is_processed')
                || ! $checkout->getAttribute('gateway_reference')) {
                throw new TapException(__('Only paid Tap checkouts can be refunded'));
            }

            $currency = $this->checkoutCurrency($checkout);

            // Pending refunds reserve their amount so two refunds can never exceed the charge.
            $reservedMinor = $this->refundsOf($checkout)
                ->whereIn('status', [self::REFUND_PENDING, self::REFUND_REFUNDED, self::REFUND_FLAGGED])
                ->get()
                ->sum(fn (Refund $refund) => Money::toMinor($refund->getAttribute('amount'), $currency));

            $availableMinor = Money::toMinor($checkout->getAttribute('amount'), $currency) - $reservedMinor;
            $amountMinor = $amount === null ? $availableMinor : Money::toMinor($amount, $currency);

            if ($amountMinor <= 0 || $amountMinor > $availableMinor) {
                throw new TapException(sprintf(
                    'Refund amount must be greater than 0 and at most %s.',
                    Money::format(max($availableMinor, 0), $currency)
                ));
            }

            return Refund::create([
                'title' => 'Tap refund',
                'amount' => Money::toFloat($amountMinor, $currency),
                'refundable_id' => $checkout->getKey(),
                'refundable_type' => PaymentGatewayCheckout::class,
                'status' => self::REFUND_PENDING,
            ]);
        });

        $currency = $this->checkoutCurrency($checkout);

        try {
            $response = $this->client->createRefund([
                'charge_id' => $checkout->getAttribute('gateway_reference'),
                'amount' => (float) $refund->getAttribute('amount'),
                'currency' => $currency,
                'reason' => $reason,
                'reference' => ['merchant' => $refund->getAttribute('uuid')],
                'metadata' => ['checkout_uuid' => $checkout->getAttribute('uuid')],
                'post' => ['url' => $this->webhookUrl()],
            ]);
        } catch (TapException $exception) {
            // Timeout / Tap server error: the refund may have gone through. It stays pending (its
            // amount reserved) so nobody refunds twice; the webhook settles it.
            if ($exception->getPrevious() instanceof ConnectionException || $exception->getCode() >= 500) {
                Log::critical('Tap refund with an unknown result, check it in the Tap dashboard', ['refund' => $refund->getAttribute('uuid')]);

                throw $exception;
            }

            $refund->update(['status' => self::REFUND_FAILED]);

            throw $exception;
        }

        $refund->update(['gateway_reference' => $response['id'] ?? null]);

        return $this->applyRefund($response);
    }

    /**
     * Fetch the refund from Tap and apply its status
     *
     * @param string $refundId
     *
     * @return Refund
     *
     * @throws TapException
     */
    public function syncRefund(string $refundId): Refund
    {
        return $this->applyRefund($this->client->retrieveRefund($refundId));
    }

    /**
     * Safety net for missed webhooks: re-check recent open charges and refunds
     *
     * @return array{charges: int, refunds: int, errors: int}
     */
    public function syncPending(): array
    {
        $counts = ['charges' => 0, 'refunds' => 0, 'errors' => 0];

        PaymentGatewayCheckout::query()
            ->where('payment_gateway', PaymentGatewaysEnum::TAP->value)
            ->where('is_processed', false)
            ->whereNotNull('gateway_reference')
            ->where('created_at', '>=', now()->subDays(3))
            ->each(function (PaymentGatewayCheckout $checkout) use (&$counts) {
                try {
                    $this->syncCharge($checkout->getAttribute('gateway_reference'));
                    $counts['charges']++;
                } catch (Throwable $exception) {
                    report($exception);
                    $counts['errors']++;
                }
            });

        Refund::query()
            ->where('refundable_type', PaymentGatewayCheckout::class)
            ->where('status', self::REFUND_PENDING)
            ->whereNotNull('gateway_reference')
            ->each(function (Refund $refund) use (&$counts) {
                try {
                    $this->syncRefund($refund->getAttribute('gateway_reference'));
                    $counts['refunds']++;
                } catch (Throwable $exception) {
                    report($exception);
                    $counts['errors']++;
                }
            });

        return $counts;
    }

    /**
     * Create the order exactly like the MyFatoorah webhook does. Exceptions bubble up
     * so the transaction rolls back and the webhook / sync retries later.
     *
     * @param PaymentGatewayCheckout $checkout
     *
     * @return void
     */
    private function fulfil(PaymentGatewayCheckout $checkout): void
    {
        $payable = $checkout->payable;

        // A wallet top-up: credit the paid amount now that the payment is confirmed.
        if ($payable instanceof User) {
            WalletService::createWallet($payable, 0, (float) $checkout->getAttribute('amount'), 'wallet_topup', $checkout);

            UserNotifier::send($payable, 'wallet_topup',
                ['amount' => $checkout->getAttribute('amount')],
                [], 'wallet_topup:' . $checkout->getAttribute('uuid'));

            return;
        }

        if ($payable instanceof Order) {
            app(RenewOrderService::class)->store($checkout, $payable, $checkout->user);
        } elseif ($payable instanceof ServicePackage) {
            app(OrderService::class)->store($checkout, $payable, $checkout->user);
        } elseif ($payable instanceof Project) {
            app(OrderService::class)->storeProject($checkout, $payable, $checkout->user);
        } else {
            throw new TapException("Unsupported payable [{$checkout->getAttribute('payable_type')}].");
        }
    }

    public static function isFailedStatus(?string $status): bool
    {
        return in_array(strtoupper((string) $status), self::FAILED_CHARGE_STATUSES, true);
    }

    /** Why the payment failed, in the reader's language. */
    public static function failureReason(?string $status, ?string $locale = null): string
    {
        return __(match (strtoupper((string) $status)) {
            'DECLINED', 'RESTRICTED' => 'The bank declined the card',
            'CANCELLED', 'ABANDONED' => 'The payment was cancelled before it was completed',
            'FAILED', 'VOID' => 'The payment failed',
            'AMOUNT_MISMATCH' => 'The paid amount does not match the requested amount',
            default => 'The payment was not completed in time',
        }, [], $locale);
    }

    private function applyRefund(array $data): Refund
    {
        return DB::transaction(function () use ($data) {
            $refund = Refund::where('gateway_reference', $data['id'] ?? null)->lockForUpdate()->first()
                ?? Refund::where('uuid', data_get($data, 'reference.merchant'))->lockForUpdate()->first();

            if (! $refund) {
                throw new TapUnknownReferenceException('Unknown Tap refund ['.($data['id'] ?? '?').'].');
            }

            if (in_array($refund->getAttribute('status'), [self::REFUND_REFUNDED, self::REFUND_FAILED, self::REFUND_FLAGGED], true)) {
                return $refund;
            }

            $status = strtoupper((string) ($data['status'] ?? 'UNKNOWN'));
            $refund->setAttribute('gateway_reference', $refund->getAttribute('gateway_reference') ?? ($data['id'] ?? null));

            if ($status === 'REFUNDED') {
                $currency = strtoupper((string) ($data['currency'] ?? ''));
                $matches = $currency !== ''
                    && Money::toMinor($data['amount'] ?? 0, $currency) === Money::toMinor($refund->getAttribute('amount'), $currency);

                $refund->setAttribute('status', $matches ? self::REFUND_REFUNDED : self::REFUND_FLAGGED);

                if (! $matches) {
                    Log::critical('Tap refund does not match the requested refund', [
                        'refund' => $refund->getAttribute('uuid'),
                        'expected' => $refund->getAttribute('amount'),
                        'received' => [$data['amount'] ?? null, $data['currency'] ?? null],
                    ]);
                }
            } elseif (in_array($status, self::REFUND_FAILURES, true)) {
                $refund->setAttribute('status', self::REFUND_FAILED);
            }

            $refund->save();

            return $refund;
        });
    }

    private function chargeMatchesCheckout(array $charge, PaymentGatewayCheckout $checkout): bool
    {
        $currency = strtoupper((string) ($charge['currency'] ?? ''));

        // The captured amount must be in the checkout currency and at least the amount
        // we asked for. Tap can round the charged amount up by a minor unit, so an exact
        // match would reject legitimate payments; underpayment is still refused.
        return $currency === $this->checkoutCurrency($checkout)
            && Money::toMinor($charge['amount'] ?? 0, $currency) >= Money::toMinor($checkout->getAttribute('amount'), $currency);
    }

    private function refundsOf(PaymentGatewayCheckout $checkout)
    {
        return Refund::query()
            ->where('refundable_type', PaymentGatewayCheckout::class)
            ->where('refundable_id', $checkout->getKey());
    }

    private function customer(User $user, bool $withPhone = false): array
    {
        $name = trim((string) $user->getAttribute('name')) ?: 'Customer';
        $parts = preg_split('/\s+/u', $name, 2);

        return array_filter([
            // Reusing Tap's customer keeps every saved card of the user together.
            'id' => $user->getAttribute('tap_customer_id') ?: null,
            'first_name' => $parts[0],
            'last_name' => $parts[1] ?? null,
            'email' => $user->getAttribute('email'),
            // Tap needs a phone number to save a card.
            'phone' => $withPhone ? $this->customerPhone($user) : null,
        ]);
    }

    // ------------------------------------------------------------------ saved cards

    public function savedCardsEnabled(): bool
    {
        return (bool) config('tap.save_cards');
    }

    /**
     * The saved card chosen for this payment (request `card_id`), if any.
     *
     * @throws TapException
     */
    private function requestedSavedCard(User $user): ?UserPaymentCard
    {
        $cardId = trim((string) request()->input('card_id', ''));
        if ($cardId === '' || ! $this->savedCardsEnabled()) {
            return null;
        }

        $card = UserPaymentCard::query()
            ->where('uuid', $cardId)
            ->where('user_id', $user->getAttribute('id'))
            ->first();

        if (! $card) {
            throw new TapException(__('The selected card was not found'));
        }

        return $card;
    }

    /**
     * Save the card used now? Default yes when the feature is on; the app can send
     * save_card=0 to opt out. A phone number is required by Tap.
     */
    private function shouldSaveCard(User $user): bool
    {
        if (! $this->savedCardsEnabled()) {
            return false;
        }

        $wanted = filter_var(request()->input('save_card', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $wanted !== false && $this->customerPhone($user) !== null;
    }

    /**
     * {country_code, number} for Tap from the user's mobile and country.
     */
    private function customerPhone(User $user): ?array
    {
        $mobile = preg_replace('/\D+/', '', (string) $user->getAttribute('mobile'));
        if ($mobile === null || strlen($mobile) < 6) {
            return null;
        }

        $raw = trim((string) $user->getAttribute('mobile'));
        $countryCode = preg_replace('/\D+/', '', (string) ($user->country?->phone_code ?? '')) ?: '966';

        if (str_starts_with($raw, '+') || str_starts_with($mobile, '00')) {
            $mobile = ltrim(preg_replace('/^00/', '', $mobile), '0');
            if (str_starts_with($mobile, $countryCode)) {
                $mobile = substr($mobile, strlen($countryCode));
            } elseif (str_starts_with($mobile, '966')) {
                [$countryCode, $mobile] = ['966', substr($mobile, 3)];
            }
        } elseif (str_starts_with($mobile, $countryCode) && strlen($mobile) > 10) {
            $mobile = substr($mobile, strlen($countryCode));
        }

        $mobile = ltrim($mobile, '0');

        return strlen($mobile) >= 6 ? ['country_code' => $countryCode, 'number' => $mobile] : null;
    }

    /**
     * After a captured charge: keep Tap's customer id, and save the card when the
     * customer asked for it (or update the saved card that was used).
     * Never breaks the payment: any problem is only logged.
     */
    private function rememberCard(PaymentGatewayCheckout $checkout, array $charge): void
    {
        try {
            $user = $checkout->user;
            $customerId = (string) data_get($charge, 'customer.id', '');
            if (! $user || $customerId === '') {
                return;
            }

            if ($user->getAttribute('tap_customer_id') !== $customerId) {
                $user->forceFill(['tap_customer_id' => $customerId])->saveQuietly();
            }

            if ($usedCard = data_get($charge, 'metadata.saved_card')) {
                UserPaymentCard::query()->where('uuid', $usedCard)->update(['last_used_at' => now()]);

                return;
            }

            if (! $this->savedCardsEnabled() || (string) data_get($charge, 'metadata.save_card') !== '1') {
                return;
            }

            $contract = data_get($charge, 'payment_agreement.contract.id');
            $cardId = (string) (data_get($charge, 'card.id')
                ?: (is_string($contract) && str_starts_with($contract, 'card_') ? $contract : ''));

            if ($cardId === '') {
                Log::info('Tap did not return a saved card id (is Save Card enabled on the Tap account?)', ['charge' => $charge['id'] ?? null]);

                return;
            }

            $details = [
                'brand' => data_get($charge, 'card.brand') ?: data_get($charge, 'card.scheme'),
                'first_six' => data_get($charge, 'card.first_six'),
                'last_four' => data_get($charge, 'card.last_four'),
                'exp_month' => data_get($charge, 'card.exp_month'),
                'exp_year' => data_get($charge, 'card.exp_year'),
                'fingerprint' => data_get($charge, 'card.fingerprint'),
            ];

            // The charge does not always carry the expiry / fingerprint: read them from the card list.
            if (! $details['exp_month'] || ! $details['fingerprint']) {
                try {
                    $listed = collect(data_get($this->client->listCards($customerId), 'data', []))->firstWhere('id', $cardId);
                    if (is_array($listed)) {
                        $details['brand'] = $details['brand'] ?: ($listed['brand'] ?? null);
                        $details['first_six'] = $details['first_six'] ?: ($listed['bin'] ?? $listed['first_six'] ?? null);
                        $details['last_four'] = $details['last_four'] ?: ($listed['last4'] ?? $listed['last_four'] ?? null);
                        $details['exp_month'] = $details['exp_month'] ?: ($listed['exp_month'] ?? null);
                        $details['exp_year'] = $details['exp_year'] ?: ($listed['exp_year'] ?? null);
                        $details['fingerprint'] = $details['fingerprint'] ?: ($listed['fingerprint'] ?? null);
                    }
                } catch (\Throwable $exception) {
                    // display details are optional
                }
            }

            $values = array_merge(array_filter($details, fn ($v) => $v !== null && $v !== ''), [
                'user_id' => $user->getAttribute('id'),
                'tap_customer_id' => $customerId,
                'tap_card_id' => $cardId,
                'payment_agreement_id' => data_get($charge, 'payment_agreement.id'),
                'last_used_at' => now(),
            ]);
            $values['first_six'] = isset($values['first_six']) ? substr((string) $values['first_six'], 0, 6) : null;
            $values['last_four'] = isset($values['last_four']) ? substr((string) $values['last_four'], -4) : null;

            // The same physical card saved again replaces the old row instead of duplicating it.
            $existing = UserPaymentCard::query()->where('tap_card_id', $cardId)->first()
                ?? (! empty($values['fingerprint'])
                    ? UserPaymentCard::query()->where('user_id', $user->getAttribute('id'))->where('fingerprint', $values['fingerprint'])->first()
                    : null);

            $existing ? $existing->update($values) : UserPaymentCard::create($values);
        } catch (\Throwable $exception) {
            Log::warning('Could not save the Tap card', ['charge' => $charge['id'] ?? null, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * Remove a saved card at Tap and here.
     */
    public function deleteSavedCard(UserPaymentCard $card): void
    {
        try {
            $this->client->deleteCard($card->tap_customer_id, $card->tap_card_id);
        } catch (TapException $exception) {
            // already gone at Tap (404) is fine; anything else is logged, the card is still removed here
            if ($exception->getCode() !== 404) {
                Log::warning('Tap card delete failed', ['card' => $card->getAttribute('uuid'), 'error' => $exception->getMessage()]);
            }
        }

        $card->delete();
    }

    private function checkoutCurrency(PaymentGatewayCheckout $checkout): string
    {
        return strtoupper((string) ($checkout->getAttribute('currency') ?: $this->currency()));
    }

    private function currency(): string
    {
        return strtoupper((string) config('tap.currency', 'USD'));
    }

    private function webhookUrl(): string
    {
        return config('tap.webhook_url') ?: route('tap.webhook');
    }

    private function returnUrl(): string
    {
        return config('tap.return_url') ?: route('tap.return');
    }
}
