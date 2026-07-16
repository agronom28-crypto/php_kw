<?php
/**
 * Traffic Dashboard v3.0
 */

$BASE_DIR     = __DIR__;
$CONFIG_FILE  = $BASE_DIR . '/config.json';
$COUNTER_FILE = $BASE_DIR . '/counter.json';
$LOG_FILE     = $BASE_DIR . '/traffic.log';
$DASHBOARD_PASSWORD = 'changeme123'; // СМЕНИТЕ ПАРОЛЬ

$defaultConfig = [
    'limit'        => 100,
    'interval'     => 3600,
    'redirect_url' => 'https://example.com/',
    'unique_ip'    => true,
    'enabled'      => true,
    'trust_proxy'  => false,
    'enable_log'   => true,
];

session_start();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password']) && !isset($_POST['save'])) {
    if (hash_equals($DASHBOARD_PASSWORD, $_POST['password'])) {
        $_SESSION['dash_auth'] = true;
    } else {
        $loginError = 'Неверный пароль';
    }
}

if (empty($_SESSION['dash_auth'])) { ?>
<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8"><title>Login</title>
<style>body{font-family:sans-serif;display:flex;justify-content:center;align-items:center;height:100vh;margin:0;background:#1a1a2e;color:#eee}form{text-align:center;padding:2rem;border-radius:8px;background:#16213e}input{padding:.5rem;margin:.5rem 0;border:none;border-radius:4px;width:200px}button{padding:.5rem 1.5rem;background:#0f3460;color:#fff;border:none;border-radius:4px;cursor:pointer}.err{color:#e94560;margin:.5rem 0}</style>
</head><body><form method="post"><h2>Traffic Dashboard</h2>
<?php if (!empty($loginError)): ?><div class="err"><?= htmlspecialchars($loginError) ?></div><?php endif; ?>
<input type="password" name="password" placeholder="Пароль" autofocus required><br>
<button type="submit">Войти</button></form></body></html>
<?php exit; }

if (isset($_GET['logout'])) { session_destroy(); header('Location: dashboard.php'); exit; }

$config = $defaultConfig;
if (file_exists($CONFIG_FILE)) {
    $raw = @file_get_contents($CONFIG_FILE);
    if ($raw) { $p = json_decode($raw, true); if (is_array($p)) $config = array_merge($defaultConfig, $p); }
}

if (isset($_GET['reset']) && $_GET['reset'] === '1') {
    @file_put_contents($COUNTER_FILE, '{}', LOCK_EX);
    header('Location: dashboard.php'); exit;
}

$saveMessage = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save'])) {
    $newConfig = [
        'limit'        => max(1, (int)($_POST['limit'] ?? 100)),
        'interval'     => max(1, (int)($_POST['interval'] ?? 3600)),
        'redirect_url' => filter_var(trim($_POST['redirect_url'] ?? ''), FILTER_VALIDATE_URL) ?: $config['redirect_url'],
        'unique_ip'    => isset($_POST['unique_ip']),
        'enabled'      => isset($_POST['enabled']),
        'trust_proxy'  => isset($_POST['trust_proxy']),
        'enable_log'   => isset($_POST['enable_log']),
    ];
    $json = json_encode($newConfig, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if (@file_put_contents($CONFIG_FILE, $json, LOCK_EX) !== false) {
        $config = $newConfig;
        $saveMessage = 'ok';
    } else {
        $saveMessage = 'error';
    }
}

$counter = null;
if (file_exists($COUNTER_FILE)) {
    $raw = @file_get_contents($COUNTER_FILE);
    if ($raw) { $p = json_decode($raw, true); if (is_array($p)) $counter = $p; }
}

$currentCount = count($counter['hits'] ?? []);
$redirected   = $counter['redirected'] ?? 0;
$total        = $currentCount + $redirected;
$pctAllowed   = $total > 0 ? round(($currentCount / $total) * 100, 1) : 0;
$pctRedir     = $total > 0 ? round(($redirected / $total) * 100, 1) : 0;
$uniqueIPs    = count($counter['ips'] ?? []);

$logLines = [];
if (file_exists($LOG_FILE)) {
    $lines = @file($LOG_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines) { $logLines = array_reverse(array_slice($lines, -50)); }
}

function formatInterval(int $sec): string {
    if ($sec < 60) return $sec . ' сек';
    if ($sec < 3600) return round($sec/60) . ' мин';
    return round($sec/3600, 1) . ' ч';
}
?>
<!DOCTYPE html><html lang="ru"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Traffic Dashboard</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:"Segoe UI",sans-serif;background:#1a1a2e;color:#eee;padding:1.5rem;line-height:1.6}
.wrap{max-width:960px;margin:0 auto}
h1{font-size:1.6rem;margin-bottom:1.5rem}
h2{font-size:1.1rem;margin:1.5rem 0 .75rem;color:#aaa}
.topbar{display:flex;justify-content:space-between;align-items:center;margin-bottom:1.5rem}
.link{color:#3282b8;text-decoration:none;font-size:.9rem;margin-left:1rem}
.link.red{color:#e94560}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:1rem;margin-bottom:1.5rem}
.card{background:#16213e;padding:1.25rem;border-radius:8px;text-align:center}
.card .num{font-size:2rem;font-weight:700;margin:.4rem 0}
.card .lbl{opacity:.65;font-size:.85rem}
.green{color:#4ecca3}.red{color:#e94560}.blue{color:#3282b8}.yellow{color:#f0c929}
.bar{background:#0f3460;border-radius:8px;height:24px;margin-bottom:1.5rem;overflow:hidden;display:flex}
.bar-g{background:#4ecca3;height:100%}.bar-r{background:#e94560;height:100%}
.info{background:#16213e;border-radius:8px;padding:.9rem 1rem;font-size:.85rem;opacity:.75;margin-bottom:1.5rem}
.form-box{background:#16213e;border-radius:8px;padding:1.25rem;margin-bottom:1.5rem}
.form-row{display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-bottom:1rem}
.form-row label{display:block;font-size:.85rem;opacity:.75;margin-bottom:.3rem}
.form-row input[type=number],.form-row input[type=text],.form-row input[type=url]{width:100%;padding:.5rem;border:1px solid #0f3460;border-radius:4px;background:#0d1117;color:#eee;font-size:.95rem}
.check-row{display:flex;flex-wrap:wrap;gap:1.5rem;margin-bottom:1rem}
.check-row label{display:flex;align-items:center;gap:.4rem;font-size:.9rem;cursor:pointer}
.btn{padding:.5rem 1.5rem;border:none;border-radius:4px;cursor:pointer;font-size:.9rem}
.btn-save{background:#0f3460;color:#fff}
.btn-reset{background:#3a1a1a;color:#e94560;margin-left:.75rem;text-decoration:none;display:inline-block}
.msg-ok{color:#4ecca3;font-size:.85rem;margin-top:.5rem}
.msg-err{color:#e94560;font-size:.85rem;margin-top:.5rem}
.log-box{background:#0d1117;border:1px solid #30363d;border-radius:8px;padding:1rem;max-height:400px;overflow-y:auto}
.log-box pre{font-family:monospace;font-size:.78rem;white-space:pre-wrap;word-break:break-all}
.la{color:#4ecca3}.lr{color:#e94560}.lw{color:#ff6b6b}.ls{color:#f0c929}
.badge{display:inline-block;padding:.15rem .55rem;border-radius:4px;font-size:.75rem;font-weight:700}
.badge-on{background:#1a3a2a;color:#4ecca3}.badge-off{background:#3a1a1a;color:#e94560}
</style>
</head>
<body><div class="wrap">
<div class="topbar">
  <h1>Traffic Dashboard</h1>
  <div>
    <span class="badge <?= $config['enabled'] ? 'badge-on' : 'badge-off' ?>"><?= $config['enabled'] ? 'ВКЛ' : 'ВЫКЛ' ?></span>
    <a href="?refresh=1" class="link">Обновить</a>
    <a href="?logout=1" class="link red">Выйти</a>
  </div>
</div>

<?php if ($counter === null || empty($counter)): ?>
<div class="info">Нет данных. Лимитер ещё не получал трафик или счётчик был сброшен.</div>
<?php else: ?>
<div class="info">
  Период: <strong><?= formatInterval($config['interval']) ?></strong> &nbsp;|&nbsp;
  Лимит: <strong><?= $config['limit'] ?></strong> &nbsp;|&nbsp;
  Режим: <strong><?= $config['unique_ip'] ? 'Уникальные IP' : 'Все переходы' ?></strong> &nbsp;|&nbsp;
  Уникальных IP в окне: <strong><?= number_format($uniqueIPs) ?></strong>
</div>
<div class="grid">
  <div class="card"><div class="lbl">Допущено</div><div class="num green"><?= number_format($currentCount) ?></div><div class="lbl"><?= $pctAllowed ?>%</div></div>
  <div class="card"><div class="lbl">Перенаправлено</div><div class="num red"><?= number_format($redirected) ?></div><div class="lbl"><?= $pctRedir ?>%</div></div>
  <div class="card"><div class="lbl">Всего</div><div class="num blue"><?= number_format($total) ?></div><div class="lbl">за текущий период</div></div>
  <div class="card"><div class="lbl">Лимит</div><div class="num yellow"><?= $currentCount ?> / <?= $config['limit'] ?></div><div class="lbl"><?= formatInterval($config['interval']) ?></div></div>
</div>
<div class="bar">
  <div class="bar-g" style="width:<?= $pctAllowed ?>%"></div>
  <div class="bar-r" style="width:<?= $pctRedir ?>%"></div>
</div>
<?php endif; ?>

<h2>Настройки</h2>
<div class="form-box">
<form method="post">
  <div class="form-row">
    <div>
      <label>Лимит переходов</label>
      <input type="number" name="limit" value="<?= (int)$config['limit'] ?>" min="1" required>
    </div>
    <div>
      <label>Интервал в секундах (3600=час, 60=минута, 1=секунда)</label>
      <input type="number" name="interval" value="<?= (int)$config['interval'] ?>" min="1" required>
    </div>
  </div>
  <div class="form-row">
    <div style="grid-column:1/-1">
      <label>URL редиректа для лишнего трафика</label>
      <input type="url" name="redirect_url" value="<?= htmlspecialchars($config['redirect_url']) ?>" required>
    </div>
  </div>
  <div class="check-row">
    <label><input type="checkbox" name="unique_ip" <?= $config['unique_ip'] ? 'checked' : '' ?>> Только уникальные IP (повторные не считаются)</label>
    <label><input type="checkbox" name="enabled" <?= $config['enabled'] ? 'checked' : '' ?>> Лимитер включён</label>
    <label><input type="checkbox" name="trust_proxy" <?= $config['trust_proxy'] ? 'checked' : '' ?>> Cloudflare / прокси</label>
    <label><input type="checkbox" name="enable_log" <?= $config['enable_log'] ? 'checked' : '' ?>> Вести лог</label>
  </div>
  <button type="submit" name="save" value="1" class="btn btn-save">Сохранить</button>
  <a href="?reset=1" class="btn btn-reset" onclick="return confirm('Сбросить счётчик?')">Сбросить счётчик</a>
  <?php if ($saveMessage === 'ok'): ?><div class="msg-ok">Настройки сохранены</div><?php endif; ?>
  <?php if ($saveMessage === 'error'): ?><div class="msg-err">Ошибка. Проверьте права на запись в папку.</div><?php endif; ?>
</form>
</div>

<h2>Последние записи лога</h2>
<div class="log-box"><pre><?php
if (empty($logLines)) { echo "Лог пуст."; } else {
    foreach ($logLines as $line) {
        $clean = htmlspecialchars(preg_replace('/[^\x20-\x7E\x0A\x0D\x09]/u', '', $line));
        $class = '';
        if (strpos($clean, 'ALLOW') !== false) $class = 'la';
        elseif (strpos($clean, 'REDIRECT') !== false) $class = 'lr';
        elseif (strpos($clean, 'WARNING') !== false) $class = 'lw';
        elseif (strpos($clean, 'NEW PERIOD') !== false || strpos($clean, 'SYSTEM') !== false) $class = 'ls';
        echo '<span class="'.$class.'">'.$clean."</span>\n";
    }
}
?></pre></div>

</div></body></html>
