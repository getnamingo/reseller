<?php

/*
 * Namingo Reseller
 *
 * Copyright (c) 2026 Terbora Ltd.
 *
 * Licensed under the PolyForm Noncommercial License 1.0.0.
 * Commercial use requires separate written authorization.
 * For licensing inquiries, contact hello@terbora.com.
 *
 * See the LICENSE file distributed with this software
 * for the full license terms.
 *
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

declare(strict_types=1);

namespace Namingo\ResellerApi;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\StripeClient;
use Stripe\Webhook;

final class StripeGateway implements PaymentGateway
{
    public static function enabled(): bool
    {
        $key = Config::get('STRIPE_SECRET_KEY', '');
        return Config::get('STRIPE_WEBHOOK_SECRET') !== null
            && (preg_match('/^(sk|rk)_live_/', $key) === 1
                || !Config::production() && preg_match('/^(sk|rk)_test_/', $key) === 1);
    }

    public function __construct(private readonly string $key, private readonly string $webhookSecret)
    {
    }

    public function name(): string
    {
        return 'stripe';
    }

    public function minorUnits(string $amount, string $currency): int
    {
        $supported = explode(',', Config::get('STRIPE_CURRENCIES', 'EUR,USD,GBP,UAH,RON'));
        if (!in_array($currency, array_map('trim', $supported), true)) {
            throw new ApiException(422, 'checkout_currency', 'Stripe Checkout is unavailable for this wallet currency.');
        }
        $zeroDecimal = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
        $wholeWithTwoDigits = in_array($currency, ['ISK', 'UGX'], true);
        $threeDecimal = in_array($currency, ['BHD', 'JOD', 'KWD', 'OMR', 'TND'], true);
        $digits = $threeDecimal ? 3 : (in_array($currency, $zeroDecimal, true) ? 0 : 2);
        try {
            $decimal = BigDecimal::of($amount);
            $units = $decimal->toScale($wholeWithTwoDigits ? 0 : $digits)->withPointMovedRight($digits)->toBigInteger();
        } catch (RoundingNecessaryException) {
            throw new ApiException(422, 'checkout_precision', 'This amount cannot be paid exactly with Stripe. Use wallet credit.');
        }
        if ($units->isLessThan(1) || $units->isGreaterThan(99999999) || ($threeDecimal && !$units->mod(10)->isZero())) {
            throw new ApiException(422, 'checkout_amount', 'This amount is outside the supported Stripe Checkout range.');
        }
        return $units->toInt();
    }

    public function checkout(array $payment, string $returnUrl): array
    {
        try {
            $session = (new StripeClient($this->key))->checkout->sessions->create([
                'mode' => 'payment',
                'payment_method_types' => ['card'],
                'adaptive_pricing' => ['enabled' => false],
                'client_reference_id' => $payment['id'],
                'metadata' => ['namingo_payment' => $payment['id']],
                'success_url' => $returnUrl,
                'cancel_url' => $returnUrl,
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => strtolower($payment['currency']),
                        'unit_amount' => (int) $payment['minor_units'],
                        'product_data' => ['name' => $payment['order_id'] === null ? 'Wallet top-up' : 'Domain registration'],
                    ],
                ]],
            ], ['idempotency_key' => 'namingo-checkout-' . $payment['id']]);
        } catch (InvalidRequestException $e) {
            if (in_array($e->getStripeCode(), ['amount_too_small', 'amount_too_large', 'currency_not_supported'], true)) {
                throw new ApiException(422, 'checkout_amount_unavailable', 'Stripe cannot accept this amount or currency. Choose another wallet top-up amount or pay using wallet credit.');
            }
            throw self::checkoutFailed();
        } catch (ApiErrorException) {
            throw self::checkoutFailed();
        }
        $url = $session->url;
        if (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_HOST) !== 'checkout.stripe.com') {
            throw new ApiException(502, 'checkout_url', 'Stripe did not return an open Checkout page. Check the payment status.');
        }
        return ['session' => $session->id, 'url' => $url];
    }

    private static function checkoutFailed(): ApiException
    {
        return new ApiException(502, 'checkout_failed', 'Stripe could not open Checkout. Retry this payment or contact support.');
    }

    public function notification(string $payload, string $signature): ?array
    {
        try {
            $event = Webhook::constructEvent($payload, $signature, $this->webhookSecret);
        } catch (UnexpectedValueException | SignatureVerificationException) {
            throw new ApiException(400, 'invalid_webhook', 'Invalid Stripe notification.');
        }
        if ($event->livemode !== (str_starts_with($this->key, 'sk_live_') || str_starts_with($this->key, 'rk_live_'))) {
            throw new ApiException(400, 'webhook_mode', 'Stripe environment does not match the payment configuration.');
        }
        $object = $event->data->object->toArray();
        if (in_array($event->type, ['refund.created', 'refund.updated', 'refund.failed'], true) && ($object['object'] ?? null) === 'refund') {
            return $this->refundUpdate($object);
        }
        if (($object['object'] ?? null) !== 'checkout.session' || ($object['mode'] ?? null) !== 'payment'
            || ($object['client_reference_id'] ?? null) !== ($object['metadata']['namingo_payment'] ?? null)) {
            return null;
        }
        $kind = match ($event->type) {
            'checkout.session.completed', 'checkout.session.async_payment_succeeded' =>
                ($object['payment_status'] ?? null) === 'paid' ? 'paid' : null,
            'checkout.session.expired' => 'expired',
            default => null,
        };
        return $kind === null ? null : [
            'kind' => $kind, 'id' => $object['client_reference_id'] ?? null, 'session' => $object['id'] ?? null,
            'provider_payment' => $object['payment_intent'] ?? null, 'minor' => $object['amount_total'] ?? null,
            'currency' => strtoupper($object['currency'] ?? ''),
        ];
    }

    public function refund(array $payment): array
    {
        try {
            $refund = (new StripeClient($this->key))->refunds->create([
                'payment_intent' => $payment['provider_payment'],
                'amount' => (int) $payment['minor_units'],
                'metadata' => ['namingo_payment' => $payment['id']],
            ], ['idempotency_key' => 'namingo-refund-' . $payment['id']]);
        } catch (ApiErrorException) {
            throw new ApiException(502, 'refund_submission_pending', 'Stripe could not confirm the refund request. Retry the same refund or contact support.');
        }
        return $this->refundUpdate($refund->toArray());
    }

    private function refundUpdate(array $refund): array
    {
        return [
            'kind' => 'refund', 'id' => $refund['metadata']['namingo_payment'] ?? null,
            'provider_refund' => $refund['id'] ?? null, 'provider_payment' => $refund['payment_intent'] ?? null,
            'minor' => $refund['amount'] ?? null, 'currency' => strtoupper($refund['currency'] ?? ''),
            'refund_status' => $refund['status'] ?? null,
        ];
    }
}
