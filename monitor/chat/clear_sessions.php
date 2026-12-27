<?php
declare(strict_types=1);

// Удаление всех PHP-сессий сайта
header('Content-Type: text/plain; charset=utf-8');

$handler = ini_get('session.save_handler');
$savePath = session_save_path();

echo "Handler: {$handler}\n";
echo "Save path: {$savePath}\n";

if ($handler !== 'files') {
    exit("ОШИБКА: используется не файловое хранилище. Ничего не удалено.\n");
}

if ($savePath === '') {
    $savePath = sys_get_temp_dir();
}

// PHP может задавать путь в формате N;/path
if (preg_match('/^\d+;(.*)$/', $savePath, $m)) {
    $savePath = $m[1];
}

if (!is_dir($savePath)) {
    exit("ОШИБКА: каталог сессий не найден.\n");
}

$deleted = 0;
$errors = 0;

foreach (new DirectoryIterator($savePath) as $file) {
    if (!$file->isFile() || !preg_match('/^sess_[a-zA-Z0-9,-]+$/', $file->getFilename())) {
        continue;
    }

    if (@unlink($file->getPathname())) {
        $deleted++;
    } else {
        $errors++;
    }
}

echo "Удалено сессий: {$deleted}\n";
echo "Ошибок удаления: {$errors}\n";