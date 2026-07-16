<?php
/**
 * Traffic Limiter v3.0
 * Настройки хранятся в config.json и меняются через dashboard.php
 */

$BASE_DIR     = __DIR__;
$CONFIG_FILE  = $BASE_DIR . '/config.json';
$COUNTER_FILE = $BASE_DIR . '/counter.json';
$LOG_FILE     = $BASE_DIR . '/traffic.log';

// --- Загрузка конфига ---
$defaultConfig = [
    'limit'        => 100,
    'interval'     => 3600,
    'redirect_url' => 'https://example.com/',
    'unique_ip'    => true,
    'enabled'      => true,
    'trust_proxy'  => false,
    'enable_log'   => true,
];

$config = $defaultConfig;
if (file_exists($CONFIG_FILE)) {
    $raw = @file_get_contents($CONFIG_FILE);
    if ($raw !== false) {
        $parsed = json_decode($raw, true);
        if (is_array($parsed)) {
            $config = array_merge($defaultConfig, $parsed);
        }
    }
}

// --- Если лимитер выключен ---
if (!$config['enabled']) {
    return;
}

$LIMIT        = (int)$config['limit'];
$INTERVAL     = (int)$config['interval'];
$REDIRECT_URL = (string)$config['redirect_url'];
$UNIQUE_IP    = (bool)$config['unique_ip'];
$TRUST_PROXY  = (bool)$config['trust_proxy'];
$ENABLE_LOG   = (bool)$config['enable_log'];

// --- Функции ---
function limiterLog(string $text, string $logFile, bool $enabled): void {
    if (!$enabled) return;
    @file_put_contents($logFile, date('Y-m-d H:i:s') . " | {$text}\n", FILE_APPEND | LOCK_EX);
}

function getClientIP(bool $trustProxy): string {
    if (!$trustProxy) {
        return filter_var($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', FILTER_VALIDATE_IP) ?: '0.0.0.0';
    }
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'] as $h) {
        if (!empty($_SERVER[$h])) {
            $ip = ($h === 'HTTP_X_FORWARDED_FOR') ? trim(explode(',', $_SERVER[$h])[0]) : $_SERVER[$h];
            $v = filter_var($ip, FILTER_VALIDATE_IP);
            if ($v !== false) return $v;
        }
    }
    return filter_var($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', FILTER_VALIDATE_IP) ?: '0.0.0.0';
}

function atomicWrite(string $file, array $data): bool {
    $tmp = $file . '.tmp.' . getmypid() . '.' . mt_rand();
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) { @unlink($tmp); return false; }
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    return true;
}

// --- Основная логика ---
$clientIp = getClientIP($TRUST_PROXY);
$now      = time();

$fp = @fopen($COUNTER_FILE, 'c+');
if (!$fp) {
    @file_put_contents($COUNTER_FILE, '{}', LOCK_EX);
    $fp = @fopen($COUNTER_FILE, 'c+');
    if (!$fp) {
        limiterLog("CRITICAL: cannot open counter file", $LOG_FILE, $ENABLE_LOG);
        http_response_code(503);
        die('Service Temporarily Unavailable');
    }
}

if (!flock($fp, LOCK_EX)) {
    flock($fp, LOCK_UN); fclose($fp);
    http_response_code(503);
    die('Service Temporarily Unavailable');
}

rewind($fp);
$json = stream_get_contents($fp);
$data = null;
if ($json) {
    $decoded = json_decode($json, true);
    if (is_array($decoded)) $data = $decoded;
}

// Скользящее окно: удаляем записи старше интервала
$windowStart = $now - $INTERVAL;

if ($data === null) {
    $data = ['hits' => [], 'ips' => [], 'count' => 0, 'redirected' => 0];
}

// Очищаем старые хиты
$data['hits'] = array_values(array_filter($data['hits'] ?? [], fn($t) => $t > $windowStart));

// Очищаем старые IP
foreach (($data['ips'] ?? []) as $ip => $ts) {
    if ($ts <= $windowStart) unset($data['ips'][$ip]);
}

// Подсчёт
$shouldCount = true;

if ($UNIQUE_IP) {
    if (isset($data['ips'][$clientIp])) {
        $shouldCount = false;
    } else {
        $data['ips'][$clientIp] = $now;
        $data['hits'][] = $now;
    }
} else {
    $data['hits'][] = $now;
}

$currentCount = count($data['hits']);

// Проверка лимита
if ($shouldCount && $currentCount > $LIMIT) {
    $data['redirected'] = ($data['redirected'] ?? 0) + 1;
    atomicWrite($COUNTER_FILE, $data);
    flock($fp, LOCK_UN); fclose($fp);
    limiterLog("REDIRECT | IP={$clientIp} | COUNT={$currentCount} | LIMIT={$LIMIT}", $LOG_FILE, $ENABLE_LOG);
    while (ob_get_level()) ob_end_clean();
    header("Location: {$REDIRECT_URL}", true, 302);
    exit;
}

$data['count'] = $currentCount;
atomicWrite($COUNTER_FILE, $data);
flock($fp, LOCK_UN); fclose($fp);

if ($shouldCount) {
    limiterLog("ALLOW | IP={$clientIp} | COUNT={$currentCount}", $LOG_FILE, $ENABLE_LOG);
} else {
    limiterLog("ALLOW (repeat IP) | IP={$clientIp} | COUNT={$currentCount}", $LOG_FILE, $ENABLE_LOG);
}
