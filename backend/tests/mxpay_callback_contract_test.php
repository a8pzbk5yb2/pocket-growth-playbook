<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$cfg = [
  'mxpay' => [
    'payout_verification_confirmed' => false,
    'payout_callback_auth' => '',
    'payout_callback_url' => 'https://fruitgo.co/api/public/v1/mxpay/callback',
    'payout_status_path' => '',
    'payout_success_values' => ['success'],
    'payout_failure_values' => ['failed'],
    'payout_processing_values' => ['PROCESSING'],
  ],
];
function app_config(): array { global $cfg; return $cfg; }
function mxpay_verify_webhook_token(string $token): void {}

require dirname(__DIR__) . '/api/v1/helpers/response.php';
require dirname(__DIR__) . '/api/v1/services/withdrawals.php';
require dirname(__DIR__) . '/api/v1/controllers/WebhookController.php';

$passed = 0;
function check(bool $condition, string $rule): void {
  global $passed;
  if (!$condition) throw new RuntimeException('FAIL: ' . $rule);
  $passed++;
}
function rejects(callable $fn, string $code): bool {
  try { $fn(); } catch (ApiError $e) { return $e->errCode === $code; }
  return false;
}

// 1. Payload parsing across $_POST form-data, urlencoded raw, and JSON
$postPayload = mxpay_parse_webhook_payload('', [
  'order_id' => 'ORD123456',
  'payamount' => '5000',
  'status' => 'success',
  'tradeId' => 'TXN987654321',
  'bank_name' => 'HDFC Bank',
  'acc_number' => '123456789012',
  'acc_name' => 'Rahul Sharma',
  'ifsc' => 'HDFC0001234',
]);
check(($postPayload['order_id'] ?? '') === 'ORD123456' && ($postPayload['tradeId'] ?? '') === 'TXN987654321', 'Parses POST form payload from $_POST fallback');

$rawFormPayload = mxpay_parse_webhook_payload('order_id=ORD2&payamount=248.16&status=failed&tradeId=TXN2', []);
check(($rawFormPayload['payamount'] ?? '') === '248.16' && ($rawFormPayload['status'] ?? '') === 'failed', 'Parses x-www-form-urlencoded body');

$jsonPayload = mxpay_parse_webhook_payload('{"order_id":"ORD3","payamount":"500","status":"success","tradeId":"TXN3"}', []);
check(($jsonPayload['order_id'] ?? '') === 'ORD3', 'Parses JSON body');

// 2. Confirmed lowercase MXPay status strings
check(withdrawal_verified_status(['status' => 'success']) === 'SUCCESS', 'Maps lowercase success when configured');
check(withdrawal_verified_status(['status' => 'failed']) === 'FAILED', 'Maps lowercase failed when configured');
check(withdrawal_verified_status(['status' => true]) === 'API_UNKNOWN', 'Boolean true remains uncertain');
check(withdrawal_verified_status(['status' => 'unexpected']) === 'API_UNKNOWN', 'Unknown string stays uncertain');

// 3. MXPay payamount & tradeId field extraction + legacy compatibility
$mxSuccess = withdrawal_callback_fields($postPayload);
check($mxSuccess['net_paise'] === 500000, 'Extracts integer paise from MXPay payamount');
check($mxSuccess['status'] === 'SUCCESS', 'Maps MXPay success status');
check($mxSuccess['transaction_id'] === 'TXN987654321', 'Extracts gateway tradeId into transaction_id');
check($mxSuccess['reason'] === 'Payment successful', 'Supplies default success reason when message absent');

$mxFailed = withdrawal_callback_fields([
  'order_id' => 'ORD123456',
  'payamount' => ' 248.16 ',
  'status' => 'failed',
  'tradeId' => 'TXN_FAIL_01',
]);
check($mxFailed['net_paise'] === 24816 && $mxFailed['status'] === 'FAILED' && $mxFailed['transaction_id'] === 'TXN_FAIL_01', 'Trims payamount and extracts failed MXPay payload');

$legacy = withdrawal_callback_fields(['order_id' => 'ORD4', 'amount' => '950', 'status' => 'success', 'transaction_id' => 'TX-1', 'message' => 'Done']);
check($legacy['net_paise'] === 95000 && $legacy['transaction_id'] === 'TX-1' && $legacy['reason'] === 'Done', 'Preserves amount and transaction_id compatibility');

check(rejects(fn() => withdrawal_callback_fields(['amount' => '500', 'payamount' => '600', 'status' => 'success']), 'amount_mismatch'), 'Rejects conflicting amount vs payamount');
check(rejects(fn() => withdrawal_callback_fields(['payamount' => '1e3', 'status' => 'success']), 'validation'), 'Rejects scientific notation payamount');

// 4. Fail-closed readiness and status-query contract without payout_status_path
check(rejects(fn() => withdrawal_gateway_ready(), 'payout_verification_unconfigured'), 'Blocks approval before verification confirmed');

$cfg['mxpay']['payout_verification_confirmed'] = true;
$cfg['mxpay']['payout_callback_auth'] = 'callback_token';
putenv('MXPAY_API_KEY=isolated-test-api-key');
putenv('MXPAY_PAYOUT_CALLBACK_SECRET=isolated-callback-token');
$ready = withdrawal_gateway_ready();
check($ready['payout_callback_auth'] === 'callback_token' && $ready['payout_api_key'] === 'isolated-test-api-key', 'Allows callback_token readiness even without status path');
check(rejects(fn() => withdrawal_reconcile('WDRTEST1'), 'status_api_unconfigured'), 'Reconciliation fails closed when payout_status_path is empty');

// 5. Token callback authentication check
$_GET['token'] = 'wrong-token';
check(rejects(fn() => withdrawal_callback_auth('raw'), 'forbidden'), 'Rejects invalid callback token');
$_GET['token'] = 'isolated-callback-token';
withdrawal_callback_auth('raw');
$passed++;

// 6. Sanitizes and surfaces MXPay initiation / HTTP errors without leaking keys
$errJson = withdrawal_gateway_error_message([
  'http' => 400,
  'error' => null,
  'local_ip' => '145.79.210.92',
  'json' => ['status' => false, 'message' => 'Insufficient balance for key 7EB404D1-4F46BE59-2B1D904B-CCBA28FD-523DCDEC-6C2ED502'],
]);
check(str_contains($errJson, 'Insufficient balance') && str_contains($errJson, 'HTTP 400') && str_contains($errJson, 'Server IP: 145.79.210.92'), 'Surfaces MXPay error message, HTTP code, and public Server IP');
check(!str_contains($errJson, '7EB404D1'), 'Redacts dash-separated API keys in error messages');

$errLongIp = withdrawal_gateway_error_message([
  'http' => 200,
  'error' => null,
  'local_ip' => '2a02:4780:11:2054:0:18c7:cdc1:10',
  'json' => ['status' => false, 'message' => str_repeat('Illegal IP address detail ', 8)],
]);
check(strlen($errLongIp) <= 255 && str_contains($errLongIp, 'Server IP: 2a02:4780:11:2054:0:18c7:cdc1:10'), 'Keeps long error + IPv6 Server IP within 255 chars');

$errDualIp = withdrawal_gateway_error_message([
  'http' => 200,
  'error' => null,
  'local_ipv4' => '145.79.210.92',
  'local_ipv6' => '2a02:4780:11:2054:0:18c7:cdc1:10',
  'json' => ['status' => false, 'message' => 'Illegal IP address. Please whitelist your IP in your profile or contact support.'],
]);
check(
  strlen($errDualIp) <= 255
  && str_contains($errDualIp, 'IPv4: 145.79.210.92')
  && str_contains($errDualIp, 'IPv6: 2a02:4780:11:2054:0:18c7:cdc1:10'),
  'Includes both IPv4 and IPv6 within 255 chars when available'
);

$errPrivIp = withdrawal_gateway_error_message([
  'http' => 200,
  'error' => null,
  'local_ip' => '10.0.0.5',
  'json' => ['status' => false, 'message' => 'Illegal IP address', 'ip' => '145.79.210.92'],
]);
check(str_contains($errPrivIp, 'Server IP: 145.79.210.92') && !str_contains($errPrivIp, '10.0.0.5'), 'Prefers public gateway/resolved IP over private NAT IP');

$errTransport = withdrawal_gateway_error_message(['http' => 0, 'error' => 'transport_error_28', 'json' => null]);
check(str_contains($errTransport, 'transport_error_28'), 'Surfaces transport error details');

$errHttp = withdrawal_gateway_error_message(['http' => 502, 'error' => null, 'json' => null]);
check(str_contains($errHttp, 'HTTP 502'), 'Surfaces HTTP code on unreadable gateway response');

echo "ALL $passed MXPAY CALLBACK CONTRACT ASSERTIONS PASSED\n";

