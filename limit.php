<?php
/**
 * Traffic Limiter v2.2
 */

$LIMIT         = 100;
$MODE          = 'hour'; /* minute - hour */
$REDIRECT_URL  = 'http://7777777777.ru/'; // ссылка на лишний трафик
$UNIQUE_IP     = true;
$MAX_IPS_STORE = 50000;
$TRUST_PROXY   = false;
$ENABLE_LOG    = true;

$BASE_DIR      = __DIR__;
$COUNTER_FILE  = $BASE_DIR . '/counter.json';
$LOG_FILE      = $BASE_DIR . '/traffic.log';

function limiterLog(string $text): void {
    global $ENABLE_LOG, $LOG_FILE;
    if (!$ENABLE_LOG) return;
    @file_put_contents($LOG_FILE, date('Y-m-d H:i:s') . " | {$text}\n", FILE_APPEND | LOCK_EX);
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

function atomicWriteJson(string $file, array $data): bool {
    $tmp = $file . '.tmp.' . getmypid() . '.' . mt_rand();
    try {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (\JsonException $e) {
        limiterLog("ERROR json_encode: " . $e->getMessage());
        return false;
    }
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) { @unlink($tmp); return false; }
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    return true;
}

// --- ОСНОВНАЯ ЛОГИКА ---

$clientIp      = getClientIP($TRUST_PROXY);
$currentPeriod = ($MODE === 'hour') ? date('Y-m-d H') : date('Y-m-d H:i');

// АТОМАРНОЕ СОЗДАНИЕ: open с O_CREAT эквивалент нет, используем touch+chmod
// Но единственный надёжный способ без race — открыть c+ и принять что файл может быть пуст
// Блокировка НАКЛАДЫВАЕТСЯ СРАЗУ ПОСЛЕ ОТКРЫТИЯ, чтение ТОЛЬКО ПОСЛЕ БЛОКИРОВКИ
$fp = @fopen($COUNTER_FILE, 'c+');
if (!$fp) {
    // Файл не существует ИЛИ нет прав — создаём атомарно через file_put_contents
    // и пробуем снова. Это безопасно: file_put_contents с LOCK_EX сериализует создание.
    @file_put_contents($COUNTER_FILE, '{}', LOCK_EX);
    $fp = @fopen($COUNTER_FILE, 'c+');
    if (!$fp) {
        limiterLog("CRITICAL: Cannot open/create counter file");
        http_response_code(503);
        die('Service Temporarily Unavailable');
    }
}

if (!flock($fp, LOCK_EX)) {
    flock($fp, LOCK_UN); fclose($fp);
    limiterLog("CRITICAL: Cannot acquire lock");
    http_response_code(503);
    die('Service Temporarily Unavailable');
}

// ОБЯЗАТЕЛЬНЫЙ rewind перед чтением (позиция после fopen c+ = 0, но после любых операций — нет)
rewind($fp);
$json = stream_get_contents($fp);

$data = null;
if (is_string($json) && $json !== '') {
    try {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (is_array($decoded)) $data = $decoded;
    } catch (\JsonException $e) {
        limiterLog("WARNING: Corrupted JSON, resetting: " . $e->getMessage());
    }
}

// Инициализация / сброс периода
// ВСЕГДА инициализируем ips как массив, даже если UNIQUE_IP=false сейчас
// Это предотвращает ошибки при переключении режима внутри одного периода
if ($data === null || ($data['period'] ?? '') !== $currentPeriod) {
    if ($data !== null) {
        limiterLog("NEW PERIOD: {$currentPeriod} | OLD COUNT={$data['count']} REDIRECTED={$data['redirected']}");
    }
    $data = [
        'period'     => $currentPeriod,
        'count'      => 0,
        'redirected' => 0,
        'ips'        => [], // Всегда есть, всегда массив
    ];
}

// Гарантируем, что ips — массив (защита от битых данных)
if (!is_array($data['ips'] ?? null)) {
    $data['ips'] = [];
}

// Подсчёт
$shouldCount = true;

if ($UNIQUE_IP) {
    if (count($data['ips']) >= $MAX_IPS_STORE) { limiterLog("WARNING: IPs overflow ({$MAX_IPS_STORE}), fallback to count-all");
        $data['count']++;
    } elseif (!isset($data['ips'][$clientIp])) {
        $data['ips'][$clientIp] = true;
        $data['count']++;
    } else {
        $shouldCount = false;
    }
} else {
    // Режим "все запросы": просто инкремент, ips не трогаем
    $data['count']++;
}

// Проверка лимита
if ($data['count'] >= $LIMIT) {
    $data['redirected']++;
    atomicWriteJson($COUNTER_FILE, $data);
    flock($fp, LOCK_UN); fclose($fp);

    limiterLog("REDIRECT | IP={$clientIp} | COUNT={$data['count']} | LIMIT={$LIMIT}");
    while (ob_get_level()) ob_end_clean();
    header("Location: {$REDIRECT_URL}", true, 302);
    exit;
}

// Сохранение
atomicWriteJson($COUNTER_FILE, $data);
flock($fp, LOCK_UN); fclose($fp);

$action = $UNIQUE_IP
    ? ($shouldCount ? "ALLOW (new)" : "ALLOW (repeat)")
    : "ALLOW (hit #{$data['count']})";
limiterLog("{$action} | IP={$clientIp} | COUNT={$data['count']}");

