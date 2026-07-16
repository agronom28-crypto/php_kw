<?php
/**
 * Traffic Limiter v3.1 Автор доработки Николаенко Сергей Валерьевич ТГ для связи @nsv_01 , телефон для оплаты СБП на яндекс банк 89057972562. Стоимость 3 тр.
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

// Папка, где лежат все файлы скрипта
$BASE_DIR     = __DIR__;

// Настройки (редактируются через dashboard.php)
$CONFIG_FILE  = $BASE_DIR . '/config.json';

// Счётчик посещений за текущее окно времени
$COUNTER_FILE = $BASE_DIR . '/counter.json';

// Журнал событий: кто прошёл, кто был отправлен на редирект
$LOG_FILE     = $BASE_DIR . '/traffic.log';

// =====================================================================
// ЗНАЧЕНИЯ ПО УМОЛЧАНИЮ (если config.json отсутствует)
// =====================================================================
$defaultConfig = [
    // Максимальное кол-во пропущенных посетителей за интервал
    'limit'        => 100,

    // Интервал в СЕКУНДАХ:
    //   1     = 1 секунда (например: не более 20 чел в секунду)
    //   60    = 1 минута
    //   3600  = 1 час
    //   86400 = 1 сутки
    'interval'     => 3600,

    // Куда отправлять лишний трафик
    'redirect_url' => 'https://example.com/',

    // Режим подсчёта:
    //   true  = ТОЛЬКО УНИКАЛЬНЫЕ IP — один IP считается один раз
    //   false = ВСЕ ПЕРЕХОДЫ — повторные заходы тоже идут в лимит
    'unique_ip'    => true,

    // Включить/выключить лимитер целиком (без удаления файлов)
    'enabled'      => true,

    // Доверять прокси/Cloudflare для определения реального IP
    //   false = обычный хостинг без прокси
    //   true  = VPS за Cloudflare или другим прокси
    'trust_proxy'  => false,

    // Вести лог-файл traffic.log
    'enable_log'   => true,
];

// Загружаем настройки из config.json (если файл есть)
$config = $defaultConfig;
if (file_exists($CONFIG_FILE)) {
    $raw = @file_get_contents($CONFIG_FILE);
    if ($raw !== false) {
        $parsed = json_decode($raw, true);
        // Мержим со значениями по умолчанию на случай неполного конфига
        if (is_array($parsed)) {
            $config = array_merge($defaultConfig, $parsed);
        }
    }
}

// Если лимитер выключен — пропускаем всех без проверок
if (!$config['enabled']) {
    return; // Возвращаемся в родительский файл без прерывания
}

// Переменные рабочей логики — читаем из конфига
$LIMIT        = (int)$config['limit'];        // максимальное кол-во за интервал
$INTERVAL     = (int)$config['interval'];     // интервал в секундах
$REDIRECT_URL = (string)$config['redirect_url']; // урл редиректа
$UNIQUE_IP    = (bool)$config['unique_ip'];   // режим подсчёта
$TRUST_PROXY  = (bool)$config['trust_proxy']; // доверять прокси
$ENABLE_LOG   = (bool)$config['enable_log'];  // вести лог

// =====================================================================
// ФУНКЦИИ
// =====================================================================

/**
 * Запись в лог-файл. Пишем только если лог включён.
 */
function limiterLog(string $text, string $logFile, bool $enabled): void {
    if (!$enabled) return;
    @file_put_contents($logFile, date('Y-m-d H:i:s') . " | {$text}\n", FILE_APPEND | LOCK_EX);
}

/**
 * Определяем IP посетителя.
 * Если trust_proxy=false — берём REMOTE_ADDR (надёжно, нельзя подделать)
 * Если trust_proxy=true  — проверяем заголовки Cloudflare/прокси
 */
function getClientIP(bool $trustProxy): string {
    if (!$trustProxy) {
        // Обычный хостинг — берём прямой IP соединения
        return filter_var($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', FILTER_VALIDATE_IP) ?: '0.0.0.0';
    }
    // За Cloudflare или прокси: проверяем заголовки по приоритету
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'] as $h) {
        if (!empty($_SERVER[$h])) {
            // X-Forwarded-For может содержать цепочку IP — берём первый
            $ip = ($h === 'HTTP_X_FORWARDED_FOR') ? trim(explode(',', $_SERVER[$h])[0]) : $_SERVER[$h];
            $v = filter_var($ip, FILTER_VALIDATE_IP);
            if ($v !== false) return $v;
        }
    }
    return filter_var($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', FILTER_VALIDATE_IP) ?: '0.0.0.0';
}

/**
 * Атомарная запись JSON-файла.
 * Сначала пишем во временный файл, затем переименовываем.
 * Это защищает от повреждения файла при одновременных запросах.
 */
function atomicWrite(string $file, array $data): bool {
    $tmp = $file . '.tmp.' . getmypid() . '.' . mt_rand();
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) { @unlink($tmp); return false; }
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    return true;
}

// =====================================================================
// ОСНОВНАЯ ЛОГИКА
// =====================================================================

// Определяем IP посетителя и текущее время
$clientIp = getClientIP($TRUST_PROXY);
$now      = time(); // целое число секунд с 1970 года

// Открываем файл 'c+' — чтение+запись, создаёт если нет
$fp = @fopen($COUNTER_FILE, 'c+');
if (!$fp) {
    // Нет прав — пытаемся создать пустой файл и открыть снова
    @file_put_contents($COUNTER_FILE, '{}', LOCK_EX);
    $fp = @fopen($COUNTER_FILE, 'c+');
    if (!$fp) {
        // Нет прав на запись — ошибка хостинга, нужно дать права на папку
        limiterLog("CRITICAL: cannot open counter file", $LOG_FILE, $ENABLE_LOG);
        http_response_code(503);
        die('Service Temporarily Unavailable');
    }
}

// БЛОКИРУЕМ файл эксклюзивно.
// Без этого два одновременных запроса могут прочитать одинаковый счётчик
// и оба пройдут сверх лимита.
if (!flock($fp, LOCK_EX)) {
    flock($fp, LOCK_UN); fclose($fp);
    http_response_code(503);
    die('Service Temporarily Unavailable');
}

// Читаем текущий счётчик
rewind($fp);
$json = stream_get_contents($fp);
$data = null;
if ($json) {
    $decoded = json_decode($json, true);
    if (is_array($decoded)) $data = $decoded;
}

// Граница скользящего окна: всё что старше этой точки — уже вне интервала
$windowStart = $now - $INTERVAL;

// Инициализация пустого счётчика
if ($data === null) {
    $data = [
        'hits'       => [], // массив временных меток каждого перехода
        'ips'        => [], // массив IP => время последнего захода
        'count'      => 0,  // текущее кол-во в окне
        'redirected' => 0,  // всего перенаправлено за всё время
    ];
}

// Удаляем старые хиты (старше интервала) — это и есть скользящее окно
$data['hits'] = array_values(array_filter(
    $data['hits'] ?? [],
    fn($t) => $t > $windowStart // оставляем только записи внутри интервала
));

// Удаляем истёкшие IP (которых не было в текущем интервале)
foreach (($data['ips'] ?? []) as $ip => $ts) {
    if ($ts <= $windowStart) unset($data['ips'][$ip]);
}

// =====================================================================
// ПОДСЧЁТ ПОСЕТИТЕЛЯ
// =====================================================================
$shouldCount = true; // по умолчанию — считаем

if ($UNIQUE_IP) {
    // РЕЖИМ: УНИКАЛЬНЫЕ IP
    // Один IP занимает одно место в лимите, сколько бы раз ни зашёл
    if (isset($data['ips'][$clientIp])) {
        $shouldCount = false; // IP уже есть в окне — не считаем повторный заход
    } else {
        $data['ips'][$clientIp] = $now; // запоминаем IP с текущим временем
        $data['hits'][] = $now;         // добавляем метку времени хита
    }
} else {
    // РЕЖИМ: ВСЕ ПЕРЕХОДЫ
    // Каждый заход считается в лимите, включая повторные
    $data['hits'][] = $now;
}

// Текущее кол-во записей в скользящем окне
$currentCount = count($data['hits']);

// =====================================================================
// ПРОВЕРКА ЛИМИТА
// =====================================================================
if ($shouldCount && $currentCount > $LIMIT) {
    // Лимит превышен — считаем редирект и отправляем
    $data['redirected'] = ($data['redirected'] ?? 0) + 1;
    atomicWrite($COUNTER_FILE, $data);
    flock($fp, LOCK_UN); fclose($fp);
    limiterLog("REDIRECT | IP={$clientIp} | COUNT={$currentCount} | LIMIT={$LIMIT}", $LOG_FILE, $ENABLE_LOG);
    while (ob_get_level()) ob_end_clean(); // чистим буфер вывода
    header("Location: {$REDIRECT_URL}", true, 302); // редирект
    exit;
}

// Лимит не превышен — сохраняем данные и пропускаем
$data['count'] = $currentCount;
atomicWrite($COUNTER_FILE, $data);
flock($fp, LOCK_UN); fclose($fp);

// Пишем в лог кто прошёл
if ($shouldCount) {
    limiterLog("ALLOW | IP={$clientIp} | COUNT={$currentCount}", $LOG_FILE, $ENABLE_LOG);
} else {
    limiterLog("ALLOW (repeat IP) | IP={$clientIp} | COUNT={$currentCount}", $LOG_FILE, $ENABLE_LOG);
}
// Дальше выполняется основной файл сайта
