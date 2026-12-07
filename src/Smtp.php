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

use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

final class Smtp
{
    public static function create(): PHPMailer
    {
        $host = Config::required('SMTP_HOST');
        $security = Config::get('SMTP_SECURITY', 'tls');
        if (!in_array($security, ['tls', 'smtps', 'none'], true) || preg_match('/^[A-Za-z0-9.:-]+$/D', $host) !== 1
            || $security === 'none' && !in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            throw new RuntimeException('Configure SMTP with TLS, or an unencrypted loopback relay.');
        }

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $host;
        $mail->Port = Config::int('SMTP_PORT', 587);
        $mail->Timeout = 30;
        $mail->CharSet = 'UTF-8';
        $mail->SMTPSecure = match ($security) {
            'smtps' => PHPMailer::ENCRYPTION_SMTPS,
            'tls' => PHPMailer::ENCRYPTION_STARTTLS,
            default => '',
        };
        $mail->SMTPAutoTLS = $security !== 'none';
        $mail->SMTPDebug = 0;
        $mail->Username = Config::get('SMTP_USERNAME', '');
        $mail->SMTPAuth = $mail->Username !== '';
        if ($mail->SMTPAuth) {
            $mail->Password = Config::required('SMTP_PASSWORD');
        }
        return $mail;
    }
}
