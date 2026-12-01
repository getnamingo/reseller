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

final class Support
{
    private const PAGE_SIZE = 50;

    public static function listing(PDO $pdo, array $actor, int $page): array
    {
        $admin = (int) $actor['role'] === 0;
        $where = $admin ? '' : ' WHERE t.reseller_id = ?';
        $rows = PanelData::rows($pdo, 'SELECT t.*, owner.username AS owner_name, staff.username AS assignee_name
            FROM support_tickets t JOIN resellers owner ON owner.id = t.reseller_id
            LEFT JOIN resellers staff ON staff.id = t.assignee_id' . $where .
            ' ORDER BY t.updated_at DESC, t.id DESC LIMIT 51 OFFSET ' . (($page - 1) * self::PAGE_SIZE),
            $admin ? [] : [$actor['id']]);
        $next = count($rows) > self::PAGE_SIZE;
        if ($next) { array_pop($rows); }
        return ['tickets' => array_map([self::class, 'ticketView'], $rows), 'next' => $next];
    }

    public static function detail(PDO $pdo, array $actor, string $id, int $page): array
    {
        $ticket = self::find($pdo, $actor, $id);
        $rows = PanelData::rows($pdo, 'SELECT m.*, u.username FROM support_messages m
            JOIN resellers u ON u.id = m.author_id WHERE m.ticket_id = ?
            ORDER BY m.created_at DESC, m.id DESC LIMIT 51 OFFSET ' . (($page - 1) * self::PAGE_SIZE), [$id]);
        $next = count($rows) > self::PAGE_SIZE;
        if ($next) { array_pop($rows); }
        foreach ($rows as &$row) {
            $row['body'] = Crypto::decrypt($row['body_nonce'], $row['body_cipher'], 'support-message:' . $id . ':' . $row['id']);
            unset($row['body_nonce'], $row['body_cipher']);
        }
        unset($row);
        return ['ticket' => self::ticketView($ticket), 'messages' => $rows, 'next' => $next];
    }

    public static function create(PDO $pdo, array $actor, array $input): string
    {
        $subject = self::text($input['subject'] ?? null, 'Subject', 150);
        $body = self::text($input['message'] ?? null, 'Message', 8000);
        $id = Util::uuid();
        [$nonce, $cipher] = Crypto::encrypt($subject, 'support-ticket:' . $id);

        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO support_tickets (id, reseller_id, subject_nonce, subject_cipher) VALUES (?, ?, ?, ?)')
                ->execute([$id, $actor['id'], $nonce, $cipher]);
            self::insertMessage($pdo, $id, $actor['id'], false, $body);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $id;
    }

    public static function change(PDO $pdo, array $actor, string $id, array $input): void
    {
        $action = $input['action'] ?? null;
        $admin = (int) $actor['role'] === 0;
        $pdo->beginTransaction();
        try {
            $ticket = self::find($pdo, $actor, $id, true);
            switch ($action) {
                case 'reply':
                    if ($ticket['status'] !== 'open') {
                        throw new ApiException(409, 'ticket_closed', 'Reopen this ticket before replying.');
                    }
                    self::insertMessage($pdo, $id, $actor['id'], $admin, self::text($input['message'] ?? null, 'Message', 8000));
                    break;
                case 'close':
                case 'reopen':
                    $pdo->prepare('UPDATE support_tickets SET status = ? WHERE id = ?')
                        ->execute([$action === 'close' ? 'closed' : 'open', $id]);
                    break;
                case 'assign':
                    if (!$admin) { throw new ApiException(403, 'admin_required', 'Only administrators may assign tickets.'); }
                    $assignee = $input['assignee'] ?? null;
                    if (!is_string($assignee) || ($assignee !== '' && (!Util::isUuid($assignee)
                        || PanelData::rows($pdo, "SELECT id FROM resellers WHERE id = ? AND role = 0 AND status = 'active' FOR UPDATE", [$assignee]) === []))) {
                        throw new ApiException(422, 'invalid_assignee', 'Choose an active administrator.');
                    }
                    $pdo->prepare('UPDATE support_tickets SET assignee_id = ? WHERE id = ?')
                        ->execute([$assignee === '' ? null : $assignee, $id]);
                    break;
                default:
                    throw new ApiException(422, 'invalid_ticket_action', 'Choose a valid ticket action.');
            }
            $pdo->prepare('UPDATE support_tickets SET updated_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$id]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private static function find(PDO $pdo, array $actor, string $id, bool $lock = false): array
    {
        $own = (int) $actor['role'] !== 0;
        $sql = $lock ? 'SELECT * FROM support_tickets t' : 'SELECT t.*, owner.username AS owner_name, staff.username AS assignee_name
            FROM support_tickets t JOIN resellers owner ON owner.id = t.reseller_id
            LEFT JOIN resellers staff ON staff.id = t.assignee_id';
        $row = PanelData::rows($pdo, $sql . ' WHERE t.id = ?' . ($own ? ' AND t.reseller_id = ?' : '') . ($lock ? ' FOR UPDATE' : ''),
            $own ? [$id, $actor['id']] : [$id])[0] ?? null;
        if ($row === null) { throw new ApiException(404, 'ticket_not_found', 'Ticket was not found.'); }
        return $row;
    }

    private static function ticketView(array $ticket): array
    {
        $ticket['subject'] = Crypto::decrypt($ticket['subject_nonce'], $ticket['subject_cipher'], 'support-ticket:' . $ticket['id']);
        unset($ticket['subject_nonce'], $ticket['subject_cipher']);
        return $ticket;
    }

    private static function insertMessage(PDO $pdo, string $ticket, string $author, bool $staff, string $body): void
    {
        $id = Util::uuid();
        [$nonce, $cipher] = Crypto::encrypt($body, 'support-message:' . $ticket . ':' . $id);
        $pdo->prepare('INSERT INTO support_messages (id, ticket_id, author_id, is_staff, body_nonce, body_cipher) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$id, $ticket, $author, (int) $staff, $nonce, $cipher]);
    }

    private static function text(mixed $value, string $label, int $max): string
    {
        if (!is_string($value) || strlen($value) > 4 * $max || !mb_check_encoding($value, 'UTF-8')) {
            throw new ApiException(422, 'invalid_ticket_text', "$label must be valid text of up to $max characters.");
        }
        $value = trim($value);
        if ($value === '' || mb_strlen($value, 'UTF-8') > $max || str_contains($value, "\0")) {
            throw new ApiException(422, 'invalid_ticket_text', "$label must contain 1–$max characters.");
        }
        return $value;
    }
}
