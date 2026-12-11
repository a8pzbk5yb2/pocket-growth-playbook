<?php
declare(strict_types=1);
/** Enforces one-hour cooldown between pending deposit orders per user. */

require_once __DIR__ . '/ledger.php';

const DEPOSIT_PENDING_COOLDOWN_SECONDS = 3600;

/** Evaluates whether the latest pending deposit still blocks creating a new order. */
function deposit_pending_cooldown(?array $pendingRow, int $nowTs): ?array {
  if (!$pendingRow || ($pendingRow['status'] ?? '') !== 'pending') {
    return null;
  }
  $createdAt = trim((string)($pendingRow['created_at'] ?? ''));
  $createdTs = $createdAt !== '' ? strtotime($createdAt . ' UTC') : false;
  if ($createdTs === false) {
    return null;
  }
  $unlockTs = $createdTs + DEPOSIT_PENDING_COOLDOWN_SECONDS;
  $remaining = $unlockTs - $nowTs;
  if ($remaining <= 0) {
    return null;
  }
  return [
    'blocked' => true,
    'orderId' => (string)($pendingRow['order_id'] ?? ''),
    'amount' => isset($pendingRow['amount_paise']) ? paise_to_inr((int)$pendingRow['amount_paise']) : null,
    'createdAt' => gmdate('c', $createdTs),
    'availableAt' => gmdate('c', $unlockTs),
    'remainingSeconds' => $remaining,
  ];
}

/** Builds a clear cooldown error explaining the 1-hour wait and directing to Customer Support. */
function deposit_pending_cooldown_message(array $cooldown): string {
  $remaining = max(1, (int)($cooldown['remainingSeconds'] ?? DEPOSIT_PENDING_COOLDOWN_SECONDS));
  $mins = (int)ceil($remaining / 60);
  $waitText = $mins >= 60 ? '1 hour' : ($mins === 1 ? '1 minute' : "$mins minutes");
  $orderId = trim((string)($cooldown['orderId'] ?? ''));
  $orderLabel = $orderId !== '' ? " ($orderId)" : '';
  return "You already have a pending deposit order{$orderLabel}. A new order can be created after 1 hour ({$waitText} remaining). Please contact Customer Support.";
}

/** Returns the user's newest pending deposit row, if any. */
function deposit_latest_pending(PDO $p, int $uid): ?array {
  $s = $p->prepare("SELECT id, order_id, amount_paise, payment_link, status, created_at FROM deposits WHERE user_id = ? AND status = 'pending' ORDER BY created_at DESC, id DESC LIMIT 1");
  $s->execute([$uid]);
  $row = $s->fetch();
  return $row ?: null;
}

/** Serializes concurrent deposit attempts per user and enforces the 1-hour pending cooldown before insertion. */
function deposit_create_pending_record(PDO $p, int $uid, string $orderId, int $amountPaise): void {
  lock_wallet($p, $uid);
  $latestPending = deposit_latest_pending($p, $uid);
  $nowTs = (int)$p->query('SELECT UNIX_TIMESTAMP(UTC_TIMESTAMP())')->fetchColumn();
  $cooldown = deposit_pending_cooldown($latestPending, $nowTs);
  if ($cooldown !== null) {
    fail(409, 'pending_deposit_exists', deposit_pending_cooldown_message($cooldown), [
      'orderId' => (string)$cooldown['orderId'],
      'availableAt' => (string)$cooldown['availableAt'],
      'remainingSeconds' => (string)$cooldown['remainingSeconds'],
    ]);
  }
  $p->prepare("INSERT INTO deposits (order_id, user_id, amount_paise, gateway, status, created_at) VALUES (?, ?, ?, 'mxpay', 'pending', UTC_TIMESTAMP())")
    ->execute([$orderId, $uid, $amountPaise]);
}

