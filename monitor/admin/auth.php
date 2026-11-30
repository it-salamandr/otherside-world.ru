<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/config.php';
session_name('otherside_monitor_admin');
session_start();

function admin_logged_in(): bool {
    return !empty($_SESSION['monitor_admin']);
}
function admin_require_login(): void {
    if (!admin_logged_in()) {
        header('Location: index.php');
        exit;
    }
}
