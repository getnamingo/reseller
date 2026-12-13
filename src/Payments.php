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

use PDO;
use Throwable;

final class Payments
{
    public function __construct(private readonly PDO $pdo, private readonly PaymentGateway $gateway)
    {
    }

    public static function stripe(PDO $pdo): self
    {
        if (!StripeGateway::enabled()) {
            throw new ApiException(404, 'gateway_unavailable', 'Stripe payments are unavailable.');
        }
        return new self($pdo, new StripeGateway(Config::required('STRIPE_SECRET_KEY'), Config::required('STRIPE_WEBHOOK_SECRET')));
    }

    public function startDeposit(array $actor, mixed $id, mixed $amount): array
    {
        if (!is_string($id) || !Util::isUuid($id)) {
            throw new ApiException(422, 'invalid_payment_reference', 'Reload the wallet before starting a payment.');
        }
        $amount = Util::money($amount);
        $currency = $actor['currency'];
        $minor = $this->gateway->minorUnits($amount, $currency);
        $this->pdo->prepare("INSERT INTO wallet_payments (id, reseller_id, gateway, amount, minor_units, currency)
            VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id")
            ->execute([$id, $actor['id'], $this->gateway->name(), $amount, $minor, $currency]);
        $row = self::find($this->pdo, $id, $actor['id']);
        if ($row['order_id'] !== null || $row['amount'] !== $amount || $row['currency'] !== $currency || $row['gateway'] !== $this->gateway->name()) {
            throw new ApiException(409, 'idempotency_conflict', 'That reference belongs to another payment. Reload the wallet.');
        }
        return $row;
    }

    public function startOrder(string $owner, string $id): array
    {
        return Domains::withAccountLock($this->pdo, $owner, function () use ($owner, $id): array {
            Domains::refreshQuote($this->pdo, Domains::order($this->pdo, $owner, $id));
            return $this->transaction(function () use ($owner, $id): array {
                $order = Domains::order($this->pdo, $owner, $id, true);
                if ($order['status'] === 'checkout') {
                    $payment = PanelData::rows($this->pdo, "SELECT * FROM wallet_payments WHERE order_id = ? AND status = 'open'", [$id])[0] ?? null;
                    if ($payment !== null && $payment['gateway'] === $this->gateway->name()) {
                        return $payment;
                    }
                }
                Domains::requireReviewable($this->pdo, $order);
                $minor = $this->gateway->minorUnits($order['order_price'], $order['order_currency']);
                $paymentId = Util::uuid();
                $this->pdo->prepare('INSERT INTO wallet_payments (id, reseller_id, order_id, gateway, amount, minor_units, currency)
                    VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$paymentId, $owner, $id, $this->gateway->name(), $order['order_price'], $minor, $order['order_currency']]);
                $this->pdo->prepare("UPDATE panel_domain_operations SET status = 'checkout' WHERE id = ?")->execute([$id]);
                return self::find($this->pdo, $paymentId, $owner);
            });
        });
    }

    public function checkout(array $payment): ?string
    {
        if ($payment['status'] !== 'open') {
            return null;
        }
        if ($payment['checkout_url'] !== null) {
            return $payment['checkout_url'];
        }
        // Never retry an uncertain creation beyond the provider's idempotency window.
        if (strtotime($payment['created_at'] . ' UTC') <= time() - 23 * 3600) {
            throw new ApiException(409, 'checkout_needs_review', 'Contact support to verify this payment before trying again.');
        }
        $path = $payment['order_id'] === null ? '/payments/' . $payment['id'] : '/orders/' . $payment['order_id'];
        if ($payment['order_id'] !== null) {
            $order = Domains::order($this->pdo, $payment['reseller_id'], $payment['order_id']);
            $payment['label'] = Domains::orderLabel($order['data']['action']);
        }
        try {
            $checkout = $this->gateway->checkout($payment, rtrim(Config::required('PANEL_ORIGIN'), '/') . $path);
        } catch (ApiException $e) {
            if ($e->errorCode === 'checkout_amount_unavailable') {
                $this->transaction(function () use ($payment): void {
                    $update = $this->pdo->prepare("UPDATE wallet_payments SET status = 'expired'
                        WHERE id = ? AND status = 'open' AND provider_session IS NULL");
                    $update->execute([$payment['id']]);
                    if ($update->rowCount() === 1 && $payment['order_id'] !== null) {
                        $this->pdo->prepare("UPDATE panel_domain_operations SET status = 'review' WHERE id = ? AND status = 'checkout'")
                            ->execute([$payment['order_id']]);
                    }
                });
            }
            throw $e;
        }
        $this->pdo->prepare("UPDATE wallet_payments SET provider_session = ?, checkout_url = ?
            WHERE id = ? AND status = 'open' AND provider_session IS NULL")->execute([$checkout['session'], $checkout['url'], $payment['id']]);
        $current = self::find($this->pdo, $payment['id'], $payment['reseller_id']);
        return $current['status'] === 'open' ? $current['checkout_url'] : null;
    }

    public static function find(PDO $pdo, string $id, string $owner): array
    {
        return PanelData::rows($pdo, 'SELECT * FROM wallet_payments WHERE id = ? AND reseller_id = ?', [$id, $owner])[0]
            ?? throw new ApiException(404, 'payment_not_found', 'Payment was not found.');
    }

    public function webhook(string $payload, string $signature): void
    {
        $update = $this->gateway->notification($payload, $signature);
        if ($update !== null) {
            $this->apply($update);
        }
    }

    public function refund(string $owner, string $id): void
    {
        $payment = $this->transaction(function () use ($owner, $id): array {
            $payment = $this->lockedPayment($id);
            if ($payment === null || $payment['reseller_id'] !== $owner || $payment['order_id'] === null) {
                throw new ApiException(404, 'payment_not_found', 'Payment was not found.');
            }
            $order = Domains::order($this->pdo, $owner, $payment['order_id'], true);
            if ($order['status'] !== 'rejected' || !in_array($payment['status'], ['paid', 'refund_pending', 'refunded'], true)) {
                throw new ApiException(409, 'refund_unavailable', 'Only a definitively rejected order can be refunded.');
            }
            if ($payment['status'] === 'paid') {
                Ledger::refundDeposit($this->pdo, $payment, 'hold');
                $this->pdo->prepare("UPDATE wallet_payments SET status = 'refund_pending', refund_requested_at = UTC_TIMESTAMP(6)
                    WHERE id = ?")->execute([$id]);
                return self::find($this->pdo, $id, $owner);
            }
            return $payment;
        });
        if ($payment['status'] === 'refunded' || $payment['provider_refund'] !== null) {
            return;
        }
        if (strtotime($payment['refund_requested_at'] . ' UTC') <= time() - 23 * 3600) {
            throw new ApiException(409, 'refund_needs_review', 'Contact support to verify the pending refund.');
        }
        $this->apply($this->gateway->refund($payment));
    }

    private function apply(array $update): void
    {
        $id = $update['id'] ?? null;
        if (!is_string($id) || !Util::isUuid($id)) {
            return;
        }
        $this->transaction(function () use ($id, $update): void {
            $payment = $this->lockedPayment($id);
            if ($payment === null) {
                return;
            }
            if ($update['minor'] !== (int) $payment['minor_units'] || $update['currency'] !== $payment['currency']) {
                throw new ApiException(409, 'payment_mismatch', 'Provider payment details did not match.');
            }
            if ($update['kind'] === 'expired') {
                if ($payment['status'] === 'open') {
                    $this->assertSession($payment, $update);
                    $this->pdo->prepare("UPDATE wallet_payments SET status = 'expired', provider_session = ? WHERE id = ?")
                        ->execute([$update['session'], $id]);
                    $this->pdo->prepare("UPDATE panel_domain_operations SET status = 'review' WHERE id = ? AND status = 'checkout'")
                        ->execute([$payment['order_id']]);
                }
                return;
            }
            if (!self::validReference($update['provider_payment'])) {
                throw new ApiException(409, 'payment_mismatch', 'Provider payment details did not match.');
            }
            if ($update['kind'] === 'refund') {
                $this->settleRefund($payment, $update);
                return;
            }
            $this->assertSession($payment, $update);
            if (!in_array($payment['status'], ['open', 'expired'], true)) {
                if ($payment['provider_payment'] !== $update['provider_payment']) {
                    throw new ApiException(409, 'payment_mismatch', 'Provider payment reference did not match.');
                }
                return;
            }
            $this->pdo->prepare('INSERT INTO deposit_requests (id, reseller_id, client_reference, amount, currency)
                VALUES (?, ?, ?, ?, ?)')->execute([$id, $payment['reseller_id'],
                    'gateway-' . bin2hex(Crypto::hmac($id)), $payment['amount'], $payment['currency']]);
            Ledger::creditDeposit($this->pdo, $id, 'Verified ' . $this->gateway->name() . ' payment');
            $this->pdo->prepare("UPDATE wallet_payments SET status = 'paid', provider_session = ?, provider_payment = ? WHERE id = ?")
                ->execute([$update['session'], $update['provider_payment'], $id]);
            if ($payment['status'] === 'open' && $payment['order_id'] !== null) {
                // Atomically release the already saved plan for the existing EPP worker.
                $this->pdo->prepare("UPDATE panel_domain_operations SET status = 'prepared' WHERE id = ? AND status = 'checkout'")
                    ->execute([$payment['order_id']]);
            }
        });
    }

    private function settleRefund(array $payment, array $update): void
    {
        if ($payment['status'] !== 'refund_pending') {
            return;
        }
        $reference = $update['provider_refund'];
        if ($payment['provider_payment'] !== $update['provider_payment'] || !self::validReference($reference)
            || ($payment['provider_refund'] !== null && $payment['provider_refund'] !== $reference)) {
            throw new ApiException(409, 'refund_mismatch', 'Provider refund details did not match.');
        }
        $status = match ($update['refund_status']) {
            'succeeded' => 'refunded',
            'failed', 'canceled' => 'refund_failed',
            default => 'refund_pending',
        };
        if ($status !== 'refund_pending') {
            Ledger::refundDeposit($this->pdo, $payment, $status === 'refunded' ? 'succeeded' : 'failed');
        }
        $this->pdo->prepare('UPDATE wallet_payments SET status = ?, provider_refund = ? WHERE id = ?')
            ->execute([$status, $reference, $payment['id']]);
    }

    private function assertSession(array $payment, array $update): void
    {
        if (!self::validReference($update['session'])
            || ($payment['provider_session'] !== null && $payment['provider_session'] !== $update['session'])) {
            throw new ApiException(409, 'payment_mismatch', 'Provider checkout reference did not match.');
        }
    }

    private static function validReference(mixed $reference): bool
    {
        return is_string($reference) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $reference) === 1;
    }

    private function lockedPayment(string $id): ?array
    {
        return PanelData::rows($this->pdo, 'SELECT * FROM wallet_payments WHERE id = ? AND gateway = ? FOR UPDATE',
            [$id, $this->gateway->name()])[0] ?? null;
    }

    private function transaction(callable $action): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $action();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
