<?php
echo "PHP: " . PHP_VERSION . "\n";
echo "File size: " . filesize(__DIR__ . '/stats.php') . " bytes\n";
echo "First 200 chars:\n";
echo "---\n";
echo substr(file_get_contents(__DIR__ . '/stats.php'), 0, 200);
echo "\n---\n";