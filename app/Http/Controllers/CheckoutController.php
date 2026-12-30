<?php

namespace App\Http\Controllers;

use App\Models\Reservation;
use App\Models\User;
use App\Notifications\GuestAccountSetupNotification;
use App\Services\AvailabilityService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\ReservationEmailService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;

class CheckoutController extends Controller
{
    private const PAYABLE_STATUSES = ['pending', 'pending_payment', 'payment_failed'];

    private const LINK_VALID_HOURS = 48;

    public function show(Request $request, Reservation $reservation): View|RedirectResponse
    {
        if (! $this->canAccessCheckout($request, $reservation)) {
            return redirect()->route('reservation.access');
        }

        $token = $this->authorizeCheckout($request, $reservation);
        $reservation->load(['property.establishment.translations', 'property.translations', 'property.images' => fn ($query) => $query->orderBy('sort_order'), 'guest', 'paymentAttempts' => fn ($query) => $query->orderBy('id'), 'priceLines']);
        $customer = $reservation->user ?: User::query()->where('email', strtolower((string) $reservation->email))->first();
        $accountActivationRequired = $reservation->account_setup_deferred && $customer && ! $customer->email_verified_at;
        $requiresIdentitySetup = ! $request->user()?->canManageReservations()
            && (! $customer
                || ! $customer->email_verified_at
                || (! $request->user() && ! $customer->last_login_at));
        $skippedReservations = $request->session()->get('checkout_identity_skipped', []);
        if ($requiresIdentitySetup && ! $accountActivationRequired && ! in_array($reservation->id, $skippedReservations, true)) {
            return view('checkout.identity', compact('reservation', 'token'));
        }

        $paymentMethods = $this->paymentMethods($reservation);
        $isDevEnvironment = app()->environment(['local', 'testing']);
        $linkExpired = $this->isPayable($reservation) && $this->isLinkExpired($reservation);

        return view('checkout.show', compact('reservation', 'paymentMethods', 'token', 'isDevEnvironment', 'linkExpired', 'accountActivationRequired'));
    }

    public function requestIdentitySetup(Request $request, Reservation $reservation): RedirectResponse
    {
        $token = $this->authorizeCheckout($request, $reservation);
        $customer = User::query()->firstOrCreate(
            ['email' => strtolower((string) $reservation->email)],
            [
                'name' => $reservation->guest?->full_name ?: $reservation->email,
                'password' => Str::password(64),
                'role' => 'customer',
                'tenant_id' => $reservation->property?->establishment?->tenant_id,
                'locale' => $reservation->locale ?? app()->getLocale(),
                'email_booking_updates' => true,
                'email_message_updates' => true,
            ]
        );

        if ($reservation->user_id !== $customer->id) {
            $reservation->update(['user_id' => $customer->id]);
        }

        try {
            $customer->notify(new GuestAccountSetupNotification(
                Password::broker()->createToken($customer),
                $reservation->reservation_ref,
                route('checkout.show', ['reservation' => $reservation, 'token' => $token]),
            ));
        } catch (\Throwable $exception) {
            if (! $reservation->account_setup_deferred) {
                throw $exception;
            }
            Log::warning('Deferred checkout activation email could not be sent.', ['reservation_id' => $reservation->id, 'exception' => $exception]);

            return redirect()->route('checkout.show', ['reservation' => $reservation, 'token' => $token])
                ->with('account_activation_email_failed', true);
        }

        return back()->with('status', __('messages.checkout.password_setup_link_sent'))
            ->with('account_activation_email_failed', false);
    }

    public function skipIdentitySetup(Request $request, Reservation $reservation): RedirectResponse
    {
        $token = $this->authorizeCheckout($request, $reservation);
        $skippedReservations = $request->session()->get('checkout_identity_skipped', []);
        $skippedReservations[] = $reservation->id;
        $request->session()->put('checkout_identity_skipped', array_values(array_unique($skippedReservations)));

        return redirect()->route('checkout.show', ['reservation' => $reservation, 'token' => $token]);
    }

    public function accessHelp(): View
    {
        return view('checkout.access');
    }

    public function start(Request $request, Reservation $reservation, PaymentGatewayManager $manager): RedirectResponse
    {
        $token = $this->authorizeCheckout($request, $reservation);
        $this->guardPaymentIsAllowed($reservation);
        $validated = $request->validate([
            'provider' => ['required', 'string', 'in:pay_later,fedapay,paypal,cinetpay,mpesa,interac,wise,revolut'],
            'guarantee_provider' => ['nullable', 'string', 'in:fedapay,paypal,cinetpay,mpesa'],
        ]);

        $provider = $validated['provider'];
        $paymentMethods = $this->paymentMethods($reservation);
        abort_unless(in_array($provider, array_keys($paymentMethods), true), 422, 'This payment method is not available for this establishment.');

        $establishment = $reservation->property?->establishment;
        $cancellationFeePercent = (float) ($establishment?->cancellation_fee_percent ?? 0);
        $cancellationFeeHoldAmount = $establishment?->cancellationFeeHoldAmount($reservation) ?? 0.0;
        $onlineMethods = collect($paymentMethods)->except(['pay_later', 'interac', 'wise', 'revolut'])->all();

        if ($provider === 'pay_later' && $cancellationFeePercent > 0 && $cancellationFeeHoldAmount > 0 && ! empty($onlineMethods)) {
            $guaranteeProvider = $validated['guarantee_provider'] ?? array_key_first($onlineMethods);
            abort_unless(in_array($guaranteeProvider, array_keys($onlineMethods), true), 422, 'An online guarantee payment method is required for on-site payment.');

            $guaranteeGateway = $manager->resolve($guaranteeProvider, $onlineMethods[$guaranteeProvider]['mode']);
            $guaranteeAttempt = $guaranteeGateway->createIntent($reservation, [
                'idempotency_key' => $reservation->reservation_ref . '-guarantee-' . $guaranteeProvider . '-' . time(),
                'mode' => $onlineMethods[$guaranteeProvider]['mode'],
                'is_guarantee' => true,
                'amount' => $cancellationFeeHoldAmount,
                'return_url' => route('checkout.return', ['reservation' => $reservation, 'provider' => $guaranteeProvider, 'token' => $token]),
                'cancel_url' => route('checkout.cancel', ['reservation' => $reservation, 'provider' => $guaranteeProvider, 'token' => $token]),
                'webhook_url' => route('checkout.webhook', ['provider' => $guaranteeProvider]),
            ]);

            $payLaterGateway = $manager->resolve('pay_later');
            $attempt = $payLaterGateway->createIntent($reservation, [
                'idempotency_key' => $reservation->reservation_ref . '-pay_later-' . time(),
                'mode' => 'production',
            ]);

            $attempt->update([
                'payload' => array_merge((array) $attempt->payload, [
                    'guarantee_provider' => $guaranteeProvider,
                    'guarantee_amount' => $cancellationFeeHoldAmount,
                    'guarantee_attempt_id' => $guaranteeAttempt->id,
                    'guarantee_status' => $guaranteeAttempt->status,
                ]),
            ]);

            $reservation->update(['status' => 'pending_payment']);

            if ($redirectUrl = $guaranteeAttempt->payload['redirect_url'] ?? null) {
                return redirect()->away($redirectUrl);
            }

            return redirect()->route('checkout.show', ['reservation' => $reservation, 'token' => $token])->with(
                'status',
                __('messages.checkout.pay_later_guarantee_authorized', [
                    'amount' => number_format($cancellationFeeHoldAmount, 0, ',', ' '),
                    'currency' => $reservation->currency,
                ])
            );
        }

        $gateway = $manager->resolve($provider, $paymentMethods[$provider]['mode']);
        $intentContext = [
            'idempotency_key' => $reservation->reservation_ref . '-' . $provider,
            'mode' => $paymentMethods[$provider]['mode'],
            'return_url' => route('checkout.return', ['reservation' => $reservation, 'provider' => $provider, 'token' => $token]),
            'cancel_url' => route('checkout.cancel', ['reservation' => $reservation, 'provider' => $provider, 'token' => $token]),
            'webhook_url' => route('checkout.webhook', ['provider' => $provider]),
        ];
        if ($provider === 'paypal' && $establishment?->secondary_currency && $establishment->secondaryDisplayAmount((float) $reservation->total_amount) !== null) {
            $intentContext['amount'] = $establishment->secondaryDisplayAmount((float) $reservation->total_amount);
            $intentContext['currency'] = $establishment->secondary_currency;
        }
        if (in_array($provider, ['interac', 'wise', 'revolut'], true)) {
            $internationalAmount = $establishment->secondaryDisplayAmount((float) $reservation->total_amount);
            $intentContext['amount'] = $provider === 'interac'
                ? app(\App\Services\InternationalCurrencyConverter::class)->toCad((float) $internationalAmount, $establishment->secondary_currency)
                : $internationalAmount;
            $intentContext['currency'] = $provider === 'interac' ? 'CAD' : $establishment->secondary_currency;
        }
        $attempt = $gateway->createIntent($reservation, $intentContext);

        $reservation->update(['status' => 'pending_payment']);

        if ($redirectUrl = $attempt->payload['redirect_url'] ?? null) {
            return redirect()->away($redirectUrl);
        }

        return redirect()->route('checkout.show', ['reservation' => $reservation, 'token' => $token])->with(
            'status',
            __('messages.flash.payment_started', ['gateway' => $gateway->name()])
        );
    }

    private function paymentMethods(Reservation $reservation): array
    {
        $configured = $reservation->property?->establishment?->payment_methods ?? [];
        $defaults = [
            'pay_later' => ['enabled' => true, 'mode' => 'manual', 'instructions' => __('messages.checkout.pay_on_arrival_default_instructions')],
            'fedapay' => ['enabled' => false, 'mode' => 'sandbox', 'instructions' => ''],
            'paypal' => ['enabled' => false, 'mode' => 'sandbox', 'instructions' => ''],
            'cinetpay' => ['enabled' => false, 'mode' => 'sandbox', 'instructions' => ''],
            'mpesa' => ['enabled' => false, 'mode' => 'sandbox', 'instructions' => ''],
            'interac' => ['enabled' => false, 'mode' => 'manual', 'instructions' => '', 'email' => '', 'security_question' => '', 'security_answer' => ''],
            'wise' => ['enabled' => false, 'mode' => 'manual', 'instructions' => '', 'email' => ''],
            'revolut' => ['enabled' => false, 'mode' => 'manual', 'instructions' => '', 'email' => ''],
        ];

        return collect($defaults)->mapWithKeys(function (array $default, string $provider) use ($configured, $reservation) {
            $method = array_merge($default, $configured[$provider] ?? []);

            if ($provider === 'pay_later' && trim((string) $method['instructions']) === '') {
                $method['instructions'] = __('messages.checkout.pay_on_arrival_default_instructions');
            }

            if (! $method['enabled']) {
                return [];
            }

            if ($provider === 'mpesa' && $reservation->currency !== 'KES') {
                return [];
            }

            if ($provider === 'fedapay' && $reservation->currency !== 'XOF') {
                return [];
            }

            if ($provider === 'interac' && (! $reservation->property?->establishment?->secondary_currency || ! $reservation->property?->establishment?->secondary_currency_rate || app(\App\Services\InternationalCurrencyConverter::class)->toCad(1, $reservation->property?->establishment?->secondary_currency) === null)) {
                return [];
            }

            if (in_array($provider, ['wise', 'revolut'], true) && (! $reservation->property?->establishment?->secondary_currency || ! $reservation->property?->establishment?->secondary_currency_rate)) {
                return [];
            }

            return [$provider => $method];
        })->all();
    }

    public function complete(Request $request, Reservation $reservation, PaymentGatewayManager $manager, ReservationEmailService $emailService): RedirectResponse
    {
        $token = $this->authorizeCheckout($request, $reservation);
        $attempt = $reservation->paymentAttempts()->latest('id')->firstOrFail();
        abort_if($attempt->status === 'rejected', 409, __('messages.receipts.proof_rejection_unavailable'));
        // Payment confirmation is handled via PayPal, an offline transfer verified by staff, or admin-confirmed receipts; guests cannot self-confirm outside dev.
        abort_unless(app()->environment(['local', 'testing']) || $request->user()?->canManageReservations(), 403, __('messages.checkout.simulate_unavailable'));
        $gateway = $manager->resolve($attempt->provider, $attempt->payload['mode'] ?? 'sandbox');
        $attempt = $gateway->verifyStatus($attempt);

        if (! in_array($attempt->status, ['paid', 'completed'], true)) {
            return redirect()->route('checkout.show', ['reservation' => $reservation, 'token' => $token])
                ->with('error', 'Payment is still awaiting verification.');
        }

        $attempt->update([
            'status' => 'paid',
            'payload' => array_merge((array) $attempt->payload, ['verified_at' => now()->toIso8601String()]),
        ]);

        $this->confirmPaidReservation($reservation, $attempt, $emailService);
        $reservation->refresh();
        abort_unless($reservation->status === 'confirmed', 409, __('messages.checkout.payment_no_longer_available'));

        return redirect()->route('checkout.show', ['reservation' => $reservation, 'token' => $token])->with('status', __('messages.flash.payment_verified'));
    }

    public function submitOfflineProof(Request $request, Reservation $reservation, ReservationEmailService $emailService): RedirectResponse
    {
        $token = $this->authorizeCheckout($request, $reservation);
        abort_unless(in_array($reservation->status, ['pending', 'pending_payment', 'payment_failed'], true), 422, __('messages.checkout.offline_proof_unavailable'));
        $this->guardPaymentIsAllowed($reservation);

        $validated = $request->validate([
            'provider' => ['required', 'string', 'in:interac,wise,revolut'],
            'payment_proof' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'provider_reference' => ['nullable', 'string', 'max:120'],
        ]);

        $paymentMethods = $this->paymentMethods($reservation);
        abort_unless(isset($paymentMethods[$validated['provider']]), 422, __('messages.checkout.offline_proof_unavailable'));

        $attempt = $reservation->paymentAttempts()->where('provider', $validated['provider'])->latest('id')->first();
        abort_if($attempt && in_array($attempt->status, ['awaiting_validation', 'pending_validation'], true)
            && data_get($attempt->payload, 'payment_proof.path'), 409, __('messages.checkout.offline_proof_unavailable'));
        if ($attempt && in_array($attempt->status, ['rejected', 'paid', 'completed', 'refunded'], true)) {
            $attempt = null;
        }
        if (! $attempt) {
            $attempt = $reservation->paymentAttempts()->create([
                'provider' => $validated['provider'],
                'provider_reference' => $validated['provider'] . '-' . Str::lower(Str::random(12)),
                'currency' => $reservation->currency,
                'amount' => $reservation->total_amount,
                'status' => 'awaiting_validation',
                'idempotency_key' => $validated['provider'] . '-' . $reservation->id . '-' . Str::lower(Str::random(24)),
                'payload' => [],
            ]);
        }

        app(\App\Services\PaymentProofService::class)->attach($reservation, $attempt, $validated['payment_proof'], 'guest', array_filter([
            'status' => 'awaiting_validation',
            'provider_reference' => filled($validated['provider_reference'] ?? null) ? trim($validated['provider_reference']) : null,
        ]));

        $reservation->update([
            'status' => 'pending_validation',
            'notes' => trim(($reservation->notes ?? '') . PHP_EOL . 'Guest submitted payment proof for ' . $validated['provider'] . '.'),
        ]);

        $emailService->queueOfflineProofNotification($reservation, $attempt);

        return redirect()->route('checkout.show', ['reservation' => $reservation, 'token' => $token])
            ->with('status', __('messages.checkout.offline_proof_submitted'));
    }

    public function cancel(Request $request, Reservation $reservation, ReservationEmailService $emailService): RedirectResponse
    {
        $token = $this->authorizeCheckout($request, $reservation);
        abort_unless(in_array($reservation->status, ['pending', 'pending_payment', 'payment_failed'], true), 422, __('messages.checkout.cancellation_unavailable'));

        $reservation->update(['status' => 'cancelled']);

        $cancellationFee = $reservation->property?->establishment?->cancellationFeeFor($reservation) ?? 0.0;

        if ($cancellationFee > 0) {
            $reservation->priceLines()->create([
                'label' => __('messages.checkout.cancellation_fee'),
                'amount' => $cancellationFee,
                'currency' => $reservation->currency,
            ]);
        }

        $emailService->queueStatusUpdate($reservation, 'cancelled');

        return redirect()->route('checkout.show', ['reservation' => $reservation, 'token' => $token])
            ->with('status', $cancellationFee > 0
                ? __('messages.checkout.cancelled_with_fee', ['amount' => number_format($cancellationFee, 0, ',', ' '), 'currency' => $reservation->currency])
                : __('messages.checkout.cancelled'));
    }

    public function providerCancel(Request $request, Reservation $reservation, string $provider): RedirectResponse
    {
        abort_unless(in_array($provider, ['paypal', 'fedapay', 'cinetpay', 'mpesa'], true), 404);
        $token = $this->authorizeCheckout($request, $reservation);

        return redirect()->route('checkout.show', ['reservation' => $reservation, 'token' => $token])
            ->with('status', __('messages.checkout.payment_cancelled'));
    }

    public function return(Request $request, Reservation $reservation, string $provider, PaymentGatewayManager $manager, ReservationEmailService $emailService): RedirectResponse
    {
        $token = $this->authorizeCheckout($request, $reservation);
        $attempt = $reservation->paymentAttempts()->where('provider', $provider)->latest()->firstOrFail();
        $attempt = $manager->resolve($provider, $attempt->payload['mode'] ?? 'sandbox')->verifyStatus($attempt);

        if (in_array($attempt->status, ['paid', 'completed'], true)) {
            $this->confirmPaidReservation($reservation, $attempt, $emailService);
            $reservation->refresh();

            if ($reservation->status === 'confirmed') {
                return redirect()->route('checkout.show', ['reservation' => $reservation, 'token' => $token])->with('status', __('messages.flash.payment_verified'));
            }
        }

        if ($attempt->status === 'pending_validation' && in_array($reservation->status, self::PAYABLE_STATUSES, true)) {
            $reservation->update(['status' => 'pending_validation']);
            $emailService->queueStatusUpdate($reservation->fresh(), 'pending_validation');
        }

        return redirect()->route('checkout.show', ['reservation' => $reservation, 'token' => $token])->with('error', 'Payment is awaiting confirmation.');
    }

    public function createPayPalOrder(Request $request, Reservation $reservation, PaymentGatewayManager $manager)
    {
        $token = $this->authorizeCheckout($request, $reservation);
        $this->guardPaymentIsAllowed($reservation);
        $paymentMethods = $this->paymentMethods($reservation);

        abort_unless(isset($paymentMethods['paypal']), 422, 'PayPal is not available for this establishment.');

        $isGuarantee = $request->boolean('is_guarantee');
        $establishment = $reservation->property?->establishment;
        $amount = $isGuarantee ? ($establishment?->cancellationFeeHoldAmount($reservation) ?? $reservation->total_amount) : $reservation->total_amount;
        $paypalCurrency = $reservation->currency;
        if (! in_array($paypalCurrency, ['EUR', 'USD', 'GBP', 'CAD', 'AUD', 'CHF'], true)) {
            $paypalCurrency = $establishment?->secondary_currency;
            if ($paypalCurrency && $establishment->secondaryDisplayAmount((float) $amount) !== null) {
                $amount = $establishment->secondaryDisplayAmount((float) $amount);
            }
        }

        $gateway = $manager->resolve('paypal', $paymentMethods['paypal']['mode']);
        $attempt = $gateway->createIntent($reservation, [
            'idempotency_key' => $reservation->reservation_ref . '-paypal-' . ($isGuarantee ? 'guarantee-' : '') . time(),
            'mode' => $paymentMethods['paypal']['mode'],
            'is_guarantee' => $isGuarantee,
            'amount' => $amount,
            'currency' => $paypalCurrency,
            'return_url' => route('checkout.return', ['reservation' => $reservation, 'provider' => 'paypal', 'token' => $token]),
            'cancel_url' => route('checkout.provider-cancel', ['reservation' => $reservation, 'provider' => 'paypal', 'token' => $token]),
        ]);

        $reservation->update(['status' => 'pending_payment']);

        return response()->json([
            'orderID' => $attempt->provider_reference,
            'attempt_id' => $attempt->id,
            'is_guarantee' => $isGuarantee,
        ]);
    }

    public function capturePayPalOrder(Request $request, Reservation $reservation, PaymentGatewayManager $manager, ReservationEmailService $emailService)
    {
        $token = $this->authorizeCheckout($request, $reservation);
        $this->guardPaymentIsAllowed($reservation);
        $paymentMethods = $this->paymentMethods($reservation);

        abort_unless(isset($paymentMethods['paypal']), 422, 'PayPal is not available for this establishment.');

        $orderID = (string) $request->input('orderID');
        $attempt = $reservation->paymentAttempts()
            ->where('provider', 'paypal')
            ->where('provider_reference', $orderID)
            ->latest()
            ->first();

        abort_unless($orderID !== '' && $attempt, 404, 'Unknown PayPal order.');
        abort_unless(in_array($attempt->status, ['created', 'pending'], true), 409, 'PayPal order cannot be captured.');

        $gateway = $manager->resolve('paypal', $paymentMethods['paypal']['mode']);
        $attempt = $gateway->verifyStatus($attempt);

        if (in_array($attempt->status, ['paid', 'completed', 'authorized'], true)) {
            $isGuarantee = (bool) ($attempt->payload['is_guarantee'] ?? false);

            if ($isGuarantee) {
                $payLaterGateway = $manager->resolve('pay_later');
                $payLaterAttempt = $payLaterGateway->createIntent($reservation, [
                    'idempotency_key' => $reservation->reservation_ref . '-pay_later-' . time(),
                    'mode' => 'production',
                ]);
                $payLaterAttempt->update([
                    'payload' => array_merge((array) $payLaterAttempt->payload, [
                        'guarantee_provider' => 'paypal',
                        'guarantee_amount' => $attempt->amount,
                        'guarantee_attempt_id' => $attempt->id,
                        'guarantee_status' => $attempt->status,
                    ]),
                ]);

                $reservation->update([
                    'status' => 'pending_payment',
                    'notes' => trim(($reservation->notes ?? '') . PHP_EOL . 'Cancellation guarantee hold authorized via PayPal Smart Buttons.'),
                ]);
            } else {
                $this->confirmPaidReservation($reservation, $attempt, $emailService);
                $reservation->refresh();
            }

            if (! $isGuarantee && $reservation->status !== 'confirmed') {
                return response()->json(['status' => 'FAILED', 'message' => __('messages.checkout.payment_no_longer_available')], 409);
            }

            return response()->json([
                'status' => 'COMPLETED',
                'redirect_url' => route('checkout.show', ['reservation' => $reservation, 'token' => $token]),
            ]);
        }

        if ($attempt->status === 'pending_validation' && in_array($reservation->status, self::PAYABLE_STATUSES, true)) {
            $statusChanged = $reservation->status !== 'pending_validation';
            $reservation->update(['status' => 'pending_validation']);
            if ($statusChanged) {
                $emailService->queueStatusUpdate($reservation->fresh(), 'pending_validation');
            }
        }

        return response()->json(['status' => 'PENDING', 'message' => 'Payment awaiting confirmation.'], 400);
    }

    public function webhook(Request $request, string $provider, PaymentGatewayManager $manager, ReservationEmailService $emailService)
    {
        abort_unless(in_array($provider, ['pay_later', 'fedapay', 'paypal', 'cinetpay', 'mpesa', 'interac', 'wise', 'revolut'], true), 404, 'Unsupported payment provider.');

        abort_unless($this->validWebhookSignature($request, $provider), 403, 'Invalid webhook signature.');

        $mode = match ($provider) {
            'fedapay' => config('services.fedapay.environment') === 'production' ? 'production' : 'sandbox',
            'paypal' => config('services.paypal.environment') === 'production' ? 'production' : 'sandbox',
            'cinetpay' => config('services.cinetpay.environment') === 'production' ? 'production' : 'sandbox',
            'mpesa' => config('services.mpesa.environment') === 'production' ? 'production' : 'sandbox',
            default => 'sandbox',
        };
        $attempt = $manager->resolve($provider, $mode)->handleWebhook($request);

        if ($attempt && $attempt->reservation) {
            if (in_array($attempt->status, ['paid', 'completed'], true) && $this->webhookIndicatesPayment($request, $provider)) {
                [$callbackAmount, $callbackCurrency] = $this->webhookPaymentDetails($request, $provider);
                if (! $this->webhookPaymentMatchesAttempt($callbackAmount, $callbackCurrency, $attempt)) {
                    $attempt->update([
                        'status' => 'pending_validation',
                        'payload' => array_merge((array) $attempt->payload, [
                            'review_required_reason' => 'amount_currency_mismatch',
                            'callback_amount' => $this->safeCallbackAmount($callbackAmount),
                            'callback_currency' => $this->safeCallbackCurrency($callbackCurrency),
                        ]),
                    ]);

                    if (! in_array($attempt->reservation->status, ['cancelled', 'no_show', 'confirmed', 'checked_in', 'completed'], true)) {
                        $statusChanged = $attempt->reservation->status !== 'pending_validation';
                        $attempt->reservation->update(['status' => 'pending_validation']);
                        if ($statusChanged) {
                            $emailService->queueStatusUpdate($attempt->reservation->fresh(), 'pending_validation');
                        }
                    }
                } else {
                    $this->confirmPaidReservation($attempt->reservation, $attempt, $emailService);
                }
            } elseif (in_array($attempt->status, ['failed', 'cancelled'], true)) {
                if ($this->markReservationPaymentFailed($attempt->reservation)) {
                    $emailService->queueStatusUpdate($attempt->reservation->fresh(), 'payment_failed');
                }
            }
        }

        return response()->json(['ok' => true, 'provider' => $provider, 'status' => $attempt?->status ?? 'ignored']);
    }

    private function webhookIndicatesPayment(Request $request, string $provider): bool
    {
        if ($provider === 'paypal') {
            return data_get($request->json()->all(), 'event_type') === 'PAYMENT.CAPTURE.COMPLETED';
        }

        if ($provider === 'mpesa') {
            return (int) data_get($request->all(), 'Body.stkCallback.ResultCode', -1) === 0;
        }

        $status = data_get($request->all(), 'status', data_get($request->all(), 'transaction.status'));

        return in_array($status, ['paid', 'completed', 'approved'], true);
    }

    private function webhookPaymentDetails(Request $request, string $provider): array
    {
        if ($provider === 'paypal') {
            return [
                data_get($request->json()->all(), 'resource.amount.value'),
                data_get($request->json()->all(), 'resource.amount.currency_code'),
            ];
        }

        if ($provider === 'mpesa') {
            $items = data_get($request->all(), 'Body.stkCallback.CallbackMetadata.Item', []);
            $amount = collect($items)->firstWhere('Name', 'Amount')['Value'] ?? null;

            return [$amount, is_numeric($amount) ? 'KES' : null];
        }

        $payload = $request->all();

        return [
            data_get($payload, 'amount', data_get($payload, 'resource.amount.value')),
            data_get($payload, 'currency', data_get($payload, 'currency_code', data_get($payload, 'resource.amount.currency_code'))),
        ];
    }

    private function safeCallbackAmount(mixed $amount): ?string
    {
        if (! is_scalar($amount)) {
            return null;
        }

        $value = trim((string) $amount);

        return preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $value) ? $value : null;
    }

    private function safeCallbackCurrency(mixed $currency): ?string
    {
        if (! is_string($currency)) {
            return null;
        }

        $value = strtoupper(trim($currency));

        return preg_match('/^[A-Z]{3}$/D', $value) ? $value : null;
    }

    private function webhookPaymentMatchesAttempt(mixed $receivedAmount, mixed $receivedCurrency, \App\Models\PaymentAttempt $attempt): bool
    {
        if (! is_scalar($receivedAmount) || ! is_string($receivedCurrency)) {
            return false;
        }

        $normalizeAmount = static function (mixed $amount): ?string {
            if (! is_scalar($amount)) {
                return null;
            }

            $value = trim((string) $amount);
            if (! preg_match('/^\d+(?:\.\d{1,2})?$/D', $value)) {
                return null;
            }

            [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
            $whole = ltrim($whole, '0') ?: '0';
            $fraction = rtrim($fraction, '0');

            return $whole . ($fraction === '' ? '' : '.' . $fraction);
        };

        $expectedAmount = $normalizeAmount($attempt->amount);
        $actualAmount = $normalizeAmount($receivedAmount);

        return $expectedAmount !== null
            && $actualAmount !== null
            && $expectedAmount === $actualAmount
            && strtoupper(trim($receivedCurrency)) === strtoupper((string) $attempt->currency);
    }

    private function canAccessCheckout(Request $request, Reservation $reservation): bool
    {
        $token = (string) $request->query('token', $request->input('token', ''));
        $owner = $request->user();

        return ($owner && ($reservation->user_id === $owner->id || strtolower((string) $reservation->email) === strtolower((string) $owner->email)))
            || ($reservation->checkout_token && $token && hash_equals($reservation->checkout_token, $token));
    }

    private function authorizeCheckout(Request $request, Reservation $reservation): string
    {
        $token = (string) $request->query('token', $request->input('token', ''));

        abort_unless($this->canAccessCheckout($request, $reservation), 403, 'Checkout access denied.');

        return $token ?: (string) $reservation->checkout_token;
    }

    private function isPayable(Reservation $reservation): bool
    {
        return in_array($reservation->status, self::PAYABLE_STATUSES, true);
    }

    private function isLinkExpired(Reservation $reservation): bool
    {
        return (bool) $reservation->created_at?->addHours(self::LINK_VALID_HOURS)->isPast();
    }

    private function guardPaymentIsAllowed(Reservation $reservation): void
    {
        abort_unless($this->isPayable($reservation), 422, __('messages.checkout.payment_no_longer_available'));
        abort_if($this->isLinkExpired($reservation), 410, __('messages.checkout.link_expired'));
    }

    private function validWebhookSignature(Request $request, string $provider): bool
    {
        if ($provider === 'mpesa' && config('services.mpesa.environment') === 'production') {
            return filled(data_get($request->all(), 'Body.stkCallback.CheckoutRequestID'));
        }

        if ($provider === 'cinetpay' && config('services.cinetpay.environment') === 'production') {
            return filled($request->input('transaction_id'));
        }

        if ($provider === 'paypal' && config('services.paypal.environment') === 'production') {
            $accessToken = Http::asForm()
                ->withBasicAuth((string) config('services.paypal.client_id'), (string) config('services.paypal.client_secret'))
                ->post(rtrim((string) config('services.paypal.base_url'), '/') . '/v1/oauth2/token', ['grant_type' => 'client_credentials']);

            if (! $accessToken->successful() || ! $accessToken->json('access_token')) {
                return false;
            }

            $verification = Http::acceptJson()
                ->withToken($accessToken->json('access_token'))
                ->post(rtrim((string) config('services.paypal.base_url'), '/') . '/v1/notifications/verify-webhook-signature', [
                    'auth_algo' => $request->header('Paypal-Auth-Algo'),
                    'cert_url' => $request->header('Paypal-Cert-Url'),
                    'transmission_id' => $request->header('Paypal-Transmission-Id'),
                    'transmission_sig' => $request->header('Paypal-Transmission-Sig'),
                    'transmission_time' => $request->header('Paypal-Transmission-Time'),
                    'webhook_id' => config('services.paypal.webhook_id'),
                    'webhook_event' => $request->json()->all(),
                ]);

            return $verification->successful() && $verification->json('verification_status') === 'SUCCESS';
        }

        $secret = config('services.payments.webhook_secret');
        $signature = $request->header('X-Webhook-Signature');

        return filled($secret)
            && filled($signature)
            && hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature);
    }

    private function confirmPaidReservation(Reservation $reservation, \App\Models\PaymentAttempt $attempt, ReservationEmailService $emailService): bool
    {
        $confirmedNow = \Illuminate\Support\Facades\DB::transaction(function () use ($reservation): bool {
            $property = \App\Models\Property::query()
                ->with('establishment')
                ->whereKey($reservation->property_id)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedReservation = Reservation::query()
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedReservation->status === 'confirmed' || ! in_array($lockedReservation->status, self::PAYABLE_STATUSES, true)) {
                return false;
            }

            abort_unless(
                $property->status === 'published'
                    && $property->is_active
                    && $property->establishment?->is_active
                    && $property->establishment?->is_published,
                409,
                __('messages.checkout.payment_no_longer_available')
            );

            $available = app(AvailabilityService::class)->isAvailable(
                $property,
                Carbon::parse($lockedReservation->check_in),
                Carbon::parse($lockedReservation->check_out),
                $lockedReservation->id
            );
            abort_unless($available, 409, __('messages.checkout.payment_no_longer_available'));

            $lockedReservation->update(['status' => 'confirmed']);

            return true;
        });

        if ($confirmedNow) {
            $reservation->refresh();
            $emailService->queueStatusUpdate($reservation, 'confirmed');
            $emailService->issueReceiptAndQueueEmail($reservation, $attempt);
        }

        return $confirmedNow;
    }

    private function markReservationPaymentFailed(Reservation $reservation): bool
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($reservation): bool {
            \App\Models\Property::query()
                ->whereKey($reservation->property_id)
                ->lockForUpdate()
                ->firstOrFail();
            $lockedReservation = Reservation::query()
                ->whereKey($reservation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedReservation->status === 'payment_failed'
                || ! in_array($lockedReservation->status, self::PAYABLE_STATUSES, true)) {
                return false;
            }

            $lockedReservation->update(['status' => 'payment_failed']);

            return true;
        });
    }
}
