<?php
error_reporting(E_ALL);
ini_set('display_errors', '1');

echo "PHP: " . PHP_VERSION . "\n\n";

// Проверяем синтаксис stats.php
$output = [];
$return = 0;
exec('php -l ' . escapeshellarg(__DIR__ . '/stats.php') . ' 2>&1', $output, $return);

echo "Syntax check:\n";
echo implode("\n", $output) . "\n\n";

if ($return === 0) {
    echo "Syntax OK. Trying to include...\n\n";
    try {
        require_once __DIR__ . '/stats.php';
    } catch (\Throwable $e) {
        echo "FATAL: " . get_class($e) . ": " . $e->getMessage() . "\n";
        echo "File: " . $e->getFile() . ":" . $e->getLine() . "\n";
    }
}
