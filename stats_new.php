<?php
//lines Viewer v2
$STATS_PASSWORD = 'changeme123'; // ← ОБЯЗАТЕЛЬНО СМЕНИТЬ!
$COUNTER_FILE   = __DIR__ . '/counter.json';
$LOG_FILE       =iewer v2.. '/traffic.log';
$LINES_TO_SHOW  = 50;

// =========================
// АВТОРИЗАЦИЯ
// =========================
session_start();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
    if (hash_equals($STATS_PASSWORD, $_POST['password'])) {
        $_SESSION['stats_auth'] = true;
    } else {
        $error = 'Неверный пароль';
    }
}

if (empty($_SESSION['stats_auth'])) {
    ?>
    <!DOCTYPE html>
    <html lang="ru">
    <head><meta charset="UTF-8"><title>Вход в статистику</title>
    <style>body{font-family:sans-serif;display:flex;justify-content:center;align-items:center;height:100vh;margin:0;background:#1a1a2e;color:#eee}
    form{text-align:center;padding:2rem;border-radius:8px;background:#16213e}input{padding:.5rem;margin:.5rem 0;border:none;border-radius:4px;width:200px}
    button{padding:.5rem 1.5rem;background:#0f3460;color:#fff;border:none;border-radius:4px;cursor:pointer}.err{color:#e94560;margin-bottom:1rem}</style>
    </head>
    <body>
    <form method="post">
        <h2>🔒 Статистика трафика</h2>
        <?php if (!empty($error)): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <input type="password" name="password" placeholder="Пароль" autofocus required>
        <br><button type="submit">Войти</button>
    </form>
    </body></html>
    <?php
    exit;
}

// =========================
// ВЫХОД
// =========================
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: stats.php');
    exit;
}

// =========================
// ЧТЕНИЕ ДАННЫХ (READ ONLY!)
// =========================
$data = null;
if (file_exists($COUNTER_FILE)) {
    $json = @file_get_contents($COUNTER_FILE);
    if ($json !== false) {
        $data = json_decode($json, true);
    }
}

$logLines = [];
if (file_exists($LOG_FILE)) {
    $lines = @file($LOG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines !== false) {
        $logLines = array_slice($lines, -$LINES_TO_SHOW);
        $logLines = array_reverse($logLines);
    }
}

// Расчёт процентов
$allowed    = $data['count'] ?? 0;
$redirected = $data['redirected'] ?? 0;
$total      = $allowed + $redirected;
$pctAllowed = $total > 0 ? round(($allowed / $total) * 100, 1) : 0;
$pctRedir   = $total > 0 ? round(($redirected / $total) * 100, 1) : 0;
?>
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Статистика трафика</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Segoe UI',sans-serif;background:#1a1a2e;color:#eee;padding:2rem;line-height:1.6}
.container{max-width:900px;margin:0 auto}
h1{margin-bottom:1.5rem;font-size:1.8rem}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:1rem;margin-bottom:2rem}
.card{background:#16213e;padding:1.5rem;border-radius:8px;text-align:center}
.card .num{font-size:2.5rem;font-weight:700;margin:.5rem 0}
.card .label{opacity:.7;font-size:.9rem}
.green{color:#4ecca3}.red{color:#e94560}.blue{color:#3282b8}.yellow{color:#f0c929}
.bar-wrap{background:#0f3460;border-radius:8px;height:30px;margin:1rem 0;overflow:hidden;display:flex}
.bar-green{background:#4ecca3;height:100%;transition:width .3s}
.bar-red{background:#e94560;height:100%;transition:width .3s}
.info{background:#16213e;padding:1rem;border-radius:8px;margin-bottom:2rem;font-size:.9rem;opacity:.8}
.log-box{background:#0d1117;border:1px solid #30363d;border-radius:8px;padding:1rem;overflow-x:auto;max-height:500px;overflow-y:auto}
.log-box pre{font-family:'Cascadia Code','Fira Code',monospace;font-size:.8rem;white-space:pre-wrap;word-break:break-all}
.log-allow{color:#4ecca3}.log-redir{color:#e94560}.
log-sys{color:#f0c929}.log-warn{color:#ff6b6b}
.top-bar{display:flex;justify-content:space-between;align-items:center;margin-bottom:1.5rem}
.logout{color:#e94560;text-decoration:none;font-size:.9rem}
.logout:hover{text-decoration:underline}
.refresh{color:#3282b8;text-decoration:none;font-size:.9rem}
</style>
</head>
<body>
<div class="container">
    <div class="top-bar">
        <h1>📊 Статистика трафика</h1>
        <div>
            <a href="?refresh=1" class="refresh">🔄 Обновить</a> &nbsp;|&nbsp;
            <a href="?logout=1" class="logout">🚪 Выход</a>
        </div>
    </div>

    <?php if ($data === null): ?>
        <div class="info">⚠️ Нет данных. Лимитер ещё не работал или файл counter.json пуст.</div>
    <?php else: ?>
        <div class="info">
            Период: <strong><?= htmlspecialchars($data['period'] ?? 'N/A') ?></strong> &nbsp;|&nbsp;
            Уникальных IP в базе: <strong><?= number_format(count($data['ips'] ?? [])) ?></strong> &nbsp;|&nbsp;
            Режим: <strong><?= isset($data['ips']) ? 'Уникальные IP' : 'Все запросы' ?></strong>
        </div>

        <div class="grid">
            <div class="card">
                <div class="label">Допущено</div>
                <div class="num green"><?= number_format($allowed) ?></div>
                <div class="label"><?= $pctAllowed ?>%</div>
            </div>
            <div class="card">
                <div class="label">Перенаправлено</div>
                <div class="num red"><?= number_format($redirected) ?></div>
                <div class="label"><?= $pctRedir ?>%</div>
            </div>
            <div class="card">
                <div class="label">Всего запросов</div>
                <div class="num blue"><?= number_format($total) ?></div>
                <div class="label">за текущий период</div>
            </div>
            <div class="card">
                <div class="label">Лимит</div>
                <div class="num yellow"><?= number_format($allowed) ?> / ∞</div>
                <div class="label">текущий счётчик</div>
            </div>
        </div>

        <div class="bar-wrap">
            <div class="bar-green" style="width:<?= $pctAllowed ?>%"></div>
            <div class="bar-red" style="width:<?= $pctRedir ?>%"></div>
        </div>
    <?php endif; ?>

    <h2 style="margin-bottom:1rem">📋 Последние записи лога</h2>
    <div class="log-box">
        <pre><?php
        if (empty($logLines)) {
            echo "Лог пуст или файл не найден.";
        } else {
            foreach ($logLines as $line) {
                // Безопасная очистка: заменяем непечатаемые символы на 
                $clean = preg_replace('/[^\x20-\x7E\x0A\x0D\x09]/u', '', $line);
                
                $class = '';
                if (strpos($clean, 'ALLOW') !== false)     $class = 'log-allow';
                elseif (strpos($clean, 'REDIRECT') !== false) $class = 'log-redir';
                elseif (strpos($clean, 'WARNING') !== false)  $class = 'log-warn';
                elseif (strpos($clean, 'SYSTEM') !== false || strpos($clean, 'NEW PERIOD') !== false) $class = 'log-sys';

                echo '<span class="' . $class . '">' . htmlspecialchars($clean) . '</span>' . "\n";
            }
        }
        ?></pre>
    </div>
</div>
</body>
</html>