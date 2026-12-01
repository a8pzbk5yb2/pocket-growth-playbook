<?php
declare(strict_types=1);

/** Encrypted and runtime-configurable gateway/SMS setting definitions. */
const PLATFORM_SECRET_SPECS = [
  'mxpay_api_key' => ['section' => 'mxpay', 'key' => 'api_key', 'placeholders' => ['CHANGE_ME']],
  'mxpay_webhook_token' => ['section' => 'mxpay', 'key' => 'webhook_token', 'placeholders' => ['CHANGE_ME_RANDOM_HEX', 'CHANGE_ME']],
  'sms_api_key' => ['section' => 'sms', 'sub' => 'blacksms', 'key' => 'api_key', 'placeholders' => ['CHANGE_ME']],
];

const PLATFORM_GATEWAY_PLAIN_KEYS = ['mxpay_chid', 'mxpay_base_url', 'sms_provider', 'sms_sender_id', 'sms_route'];

function platform_settings_raw_map(?PDO $p = null): array {
  $pdo = $p ?? db();
  $rows = $pdo->query('SELECT setting_key, setting_value FROM platform_settings')->fetchAll();
  $out = [];
  foreach ($rows as $r) {
    $out[(string)$r['setting_key']] = (string)$r['setting_value'];
  }
  return $out;
}

function platform_config_fallback(string $key): string {
  $cfg = app_config();
  return match ($key) {
    'mxpay_api_key' => clean_placeholder((string)($cfg['mxpay']['api_key'] ?? ''), ['CHANGE_ME']),
    'mxpay_webhook_token' => clean_placeholder((string)($cfg['mxpay']['webhook_token'] ?? ''), ['CHANGE_ME_RANDOM_HEX', 'CHANGE_ME']),
    'mxpay_chid' => clean_placeholder((string)($cfg['mxpay']['chid'] ?? ''), ['CHANGE_ME']),
    'mxpay_base_url' => trim((string)($cfg['mxpay']['base_url'] ?? 'https://mxpay.one')) ?: 'https://mxpay.one',
    'sms_provider' => trim((string)($cfg['sms']['provider'] ?? 'log')) ?: 'log',
    'sms_api_key' => clean_placeholder((string)($cfg['sms']['blacksms']['api_key'] ?? ''), ['CHANGE_ME']),
    'sms_sender_id' => clean_placeholder((string)($cfg['sms']['blacksms']['sender_id'] ?? ''), ['YOUR_SENDER_ID', 'CHANGE_ME']),
    'sms_route' => (string)(int)($cfg['sms']['blacksms']['route'] ?? 1),
    default => '',
  };
}

function clean_placeholder(string $val, array $placeholders): string {
  $t = trim($val);
  return ($t === '' || in_array($t, $placeholders, true)) ? '' : $t;
}

/** Resolves an encrypted secret from DB first, falling back to config.php. */
function platform_secret_resolved(string $key, ?array $rows = null): array {
  $map = $rows ?? platform_settings_raw_map();
  $stored = $map[$key] ?? null;
  if (is_string($stored) && $stored !== '') {
    try {
      $plain = secret_decrypt($stored, $key);
      if ($plain !== '') {
        return ['value' => $plain, 'source' => 'database_encrypted', 'configured' => true, 'masked' => secret_mask($plain)];
      }
    } catch (Throwable $e) {
      log_error($e);
      return ['value' => '', 'source' => 'not_configured', 'configured' => false, 'masked' => ''];
    }
  }
  $fallback = platform_config_fallback($key);
  if ($fallback !== '') {
    return ['value' => $fallback, 'source' => 'server_config', 'configured' => true, 'masked' => secret_mask($fallback)];
  }
  return ['value' => '', 'source' => 'not_configured', 'configured' => false, 'masked' => ''];
}

/** Resolves a non-secret setting from DB first, falling back to config.php. */
function platform_setting_resolved(string $key, ?array $rows = null): string {
  $map = $rows ?? platform_settings_raw_map();
  $stored = $map[$key] ?? null;
  if (is_string($stored) && trim($stored) !== '') return trim($stored);
  return platform_config_fallback($key);
}

/** Builds safe admin API response: never leaks encrypted ciphertexts or plaintext secrets. */
function platform_settings_response_payload(?array $rows = null): array {
  $map = $rows ?? platform_settings_raw_map();
  $settings = [];
  foreach ($map as $k => $v) {
    if (array_key_exists($k, PLATFORM_SECRET_SPECS)) continue;
    $settings[$k] = $v;
  }
  foreach (PLATFORM_GATEWAY_PLAIN_KEYS as $k) {
    if (!array_key_exists($k, $settings) || $settings[$k] === '') {
      $fallback = platform_config_fallback($k);
      if ($fallback !== '') $settings[$k] = $fallback;
    }
  }
  $secrets = [];
  foreach (array_keys(PLATFORM_SECRET_SPECS) as $sk) {
    $r = platform_secret_resolved($sk, $map);
    $secrets[$sk] = [
      'configured' => $r['configured'],
      'source' => $r['source'],
      'masked' => $r['masked'],
    ];
  }
  return ['settings' => $settings, 'secrets' => $secrets];
}

