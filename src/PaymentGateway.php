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

interface PaymentGateway
{
    public function name(): string;
    public function minorUnits(string $amount, string $currency): int;

    /** Returns the provider's checkout ID and hosted URL for the payment's stable idempotency key. */
    public function checkout(array $payment, string $returnUrl): array;

    /** Verifies the provider notification and normalizes it for settlement. */
    public function notification(string $payload, string $signature): ?array;

    /** Creates or recovers a refund using the payment's stable refund idempotency key. */
    public function refund(array $payment): array;
}
