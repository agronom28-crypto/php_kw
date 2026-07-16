<?php
/**
 * Traffic Limiter v3.2
 * =====================================================================
 * ЧТО ДЕЛАЕТ ЭТОТ ФАЙЛ:
 * - При каждом открытии страницы считает посетителя
 * - Если лимит не превышен — пропускает посетителя
 * - Если лимит превышен — редиректит на другой сайт
 *
 * НАСТРОЙКИ меняются через dashboard.php (браузер)
 * или вручную в файле config.json
 *
 * ПОДКЛЮЧЕНИЕ К СТРАНИЦЕ:
 * Добавьте в самое начало вашей PHP-страницы:
 *   <?php require __DIR__ . '/limit.php'; ?>
 * ИЛИ направляйте трафик напрямую на limit.php
 * =====================================================================
 */

$BASE_DIR     = __DIR__;
$CONFIG_FILE  = $BASE_DIR . '/config.json';
$COUNTER_FILE = $BASE_DIR . '/counter.json';
$LOG_FILE     = $BASE_DIR . '/traffic.log';
$LOCK_FILE    = $BASE_DIR . '/counter.lock'; // отдельный файл блокировки

// =====================================================================
// ЗНАЧЕНИЯ ПО УМОЛЧАНИЮ
// =====================================================================
$defaultConfig = [
    'limit'        => 100,
    // Интервал в СЕКУНДАХ: 1=сек, 60=мин, 3600=час, 86400=сутки
    'interval'     => 3600,
    'redirect_url' => 'https://example.com/',
    // true  = только уникальные IP
    // false = все переходы включая повторные
    'unique_ip'    => true,
    'enabled'      => true,
    // false = обычный хостинг, true = VPS за Cloudflare
    'trust_proxy'  => false,
    'enable_log'   => true,
];

$config = $defaultConfig;
if (file_exists($CONFIG_FILE)) {
    $raw = @file_get_contents($CONFIG_FILE);
    if ($raw !== false) {
        $parsed = json_decode($raw, true);
        if (is_array($parsed)) $config = array_merge($defaultConfig, $parsed);
    }
}

if (!$config['enabled']) return;

$LIMIT        = (int)$config['limit'];
$INTERVAL     = (int)$config['interval'];
$REDIRECT_URL = (string)$config['redirect_url'];
$UNIQUE_IP    = (bool)$config['unique_ip'];
$TRUST_PROXY  = (bool)$config['trust_proxy'];
$ENABLE_LOG   = (bool)$config['enable_log'];

// =====================================================================
// ФУНКЦИИ
// =====================================================================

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

// =====================================================================
// ОСНОВНАЯ ЛОГИКА
// =====================================================================

$clientIp = getClientIP($TRUST_PROXY);
$now      = time();

// Блокируем через отдельный lock-файл.
// Это надёжнее чем flock на сам счётчик, 
// потому что позволяет перезаписывать counter.json атомарно.
$lockFp = @fopen($LOCK_FILE, 'c');
if (!$lockFp || !flock($lockFp, LOCK_EX)) {
    if ($lockFp) fclose($lockFp);
    http_response_code(503);
    die('Service Temporarily Unavailable');
}

// Читаем счётчик заново при каждом запросе
$data = null;
if (file_exists($COUNTER_FILE)) {
    $raw = @file_get_contents($COUNTER_FILE);
    if ($raw) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) $data = $decoded;
    }
}

$windowStart = $now - $INTERVAL;

if ($data === null) {
    $data = [
        'hits'       => [], // временные метки переходов
        'ips'        => [], // IP => время последнего захода
        'redirected' => 0,  // всего перенаправлено
    ];
}

// Скользящее окно: удаляем записи старше интервала
$data['hits'] = array_values(array_filter(
    $data['hits'] ?? [],
    fn($t) => $t > $windowStart
));
foreach (($data['ips'] ?? []) as $ip => $ts) {
    if ($ts <= $windowStart) unset($data['ips'][$ip]);
}

// =====================================================================
// ПОДСЧЁТ ПОСЕТИТЕЛЯ
// =====================================================================
$isRepeat = false;

if ($UNIQUE_IP) {
    // РЕЖИМ: УНИКАЛЬНЫЕ IP
    if (isset($data['ips'][$clientIp])) {
        // Повторный заход с этого IP — не считаем, пропускаем
        $isRepeat = true;
    } else {
        // Новый IP — добавляем хит
        $data['ips'][$clientIp] = $now;
        $data['hits'][] = $now;
    }
} else {
    // РЕЖИМ: ВСЕ ПЕРЕХОДЫ — каждый заход идёт в счёт
    $data['hits'][] = $now;
}

$currentCount = count($data['hits']);

// =====================================================================
// ПРОВЕРКА ЛИМИТА
// =====================================================================
if (!$isRepeat && $currentCount > $LIMIT) {
    // Лимит превышен — редирект
    $data['redirected'] = ($data['redirected'] ?? 0) + 1;
    @file_put_contents($COUNTER_FILE, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
    flock($lockFp, LOCK_UN); fclose($lockFp);
    limiterLog("REDIRECT | IP={$clientIp} | COUNT={$currentCount} | LIMIT={$LIMIT}", $LOG_FILE, $ENABLE_LOG);
    while (ob_get_level()) ob_end_clean();
    header("Location: {$REDIRECT_URL}", true, 302);
    exit;
}

// Пропускаем — сохраняем данные
@file_put_contents($COUNTER_FILE, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
flock($lockFp, LOCK_UN); fclose($lockFp);

if ($isRepeat) {
    limiterLog("ALLOW (repeat IP) | IP={$clientIp} | COUNT={$currentCount}", $LOG_FILE, $ENABLE_LOG);
} else {
    limiterLog("ALLOW | IP={$clientIp} | COUNT={$currentCount}", $LOG_FILE, $ENABLE_LOG);
}
// Дальше выполняется основной файл сайта
