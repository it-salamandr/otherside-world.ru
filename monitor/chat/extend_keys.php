<?php
declare(strict_types=1);

/*
 * CHAT SESSIONS DAEMON
 *
 * RAM registry: полный $_SESSION.
 * Synchronization: 15 минут.
 * Heartbeat: 1 минута.
 * Expiration: updated_at старше месяца.
 * Disk: только PID, heartbeat, lock.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../config.php';

set_time_limit(0);
ignore_user_abort(true);

ini_set('memory_limit', '-1');
ini_set('session.gc_probability', '0');
ini_set('session.use_cookies', '0');
ini_set('session.use_trans_sid', '0');
ini_set('session.use_strict_mode', '0');
ini_set('session.lazy_write', '0');
ini_set('session.cache_limiter', '');

const SYNC_INTERVAL = 900;
const HEARTBEAT_INTERVAL = 60;
const DEAD_TIMEOUT = 1800;

// ==================================================
// FILES
// ==================================================

$dir = __DIR__;

$heartbeatFile = $dir . '/chat_sessions_daemon2.heartbeat';
$pidFile       = $dir . '/chat_sessions_daemon2.pid';
$lockFile      = $dir . '/chat_sessions_daemon2.lock';

// ==================================================
// DATABASE
// ==================================================

$db = monitor_db();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// ==================================================
// RAM REGISTRY
// ==================================================

/*
 * $registry[user_id][session_id] = [
 *     'session_data' => полный $_SESSION,
 *     'chat_keys'    => chat_keys,
 *     'last_sync'    => timestamp
 * ];
 */

$registry = [];

// ==================================================
// HEARTBEAT
// ==================================================

function heartbeat(): void
{
    global $heartbeatFile;

    file_put_contents(
        $heartbeatFile,
        (string)time(),
        LOCK_EX
    );
}

// ==================================================
// SINGLE INSTANCE
// ==================================================

$lock = fopen($lockFile, 'c');

if (!$lock) {
    exit("Cannot open lock\n");
}

if (!flock($lock, LOCK_EX | LOCK_NB)) {

    $lastHeartbeat = is_file($heartbeatFile)
        ? (int)@file_get_contents($heartbeatFile)
        : 0;

    $age = $lastHeartbeat > 0
        ? time() - $lastHeartbeat
        : PHP_INT_MAX;

    if ($age < DEAD_TIMEOUT) {
        fclose($lock);
        exit("Daemon alive. Heartbeat: {$age}s\n");
    }

    $oldPid = is_file($pidFile)
        ? (int)@file_get_contents($pidFile)
        : 0;

    // Завершаем зависший экземпляр.
    if (
        $oldPid > 1 &&
        function_exists('posix_kill') &&
        is_file("/proc/{$oldPid}/cmdline")
    ) {
        $cmdline = @file_get_contents("/proc/{$oldPid}/cmdline");

        if (
            $cmdline !== false &&
            strpos($cmdline, basename(__FILE__)) !== false
        ) {
            posix_kill($oldPid, SIGTERM);
        }
    }

    fclose($lock);

    $lock = fopen($lockFile, 'c');
    $acquired = false;

    for ($i = 0; $i < 20; $i++) {

        if (flock($lock, LOCK_EX | LOCK_NB)) {
            $acquired = true;
            break;
        }

        sleep(1);
    }

    if (!$acquired) {
        exit("Cannot acquire daemon lock\n");
    }
}

file_put_contents($pidFile, (string)getmypid());
heartbeat();

// ==================================================
// SESSION ID VALIDATION
// ==================================================

function validSid(string $sid): bool
{
    return preg_match('/^[a-zA-Z0-9,-]{1,128}$/D', $sid) === 1;
}

// ==================================================
// SESSION FILE PATH
// ==================================================

function getSessionPath(string $sid): ?string
{
    if (!validSid($sid)) {
        return null;
    }

    if (ini_get('session.save_handler') !== 'files') {
        return null;
    }

    $savePath = (string)ini_get('session.save_path');
    $depth = 0;

    if (preg_match('/^(\d+);(\d+);(.+)$/', $savePath, $m)) {
        $depth = (int)$m[1];
        $savePath = $m[3];
    } elseif (preg_match('/^(\d+);(.+)$/', $savePath, $m)) {
        $depth = (int)$m[1];
        $savePath = $m[2];
    }

    if ($depth < 0 || $depth > 10 || strlen($sid) < $depth) {
        return null;
    }

    $path = rtrim($savePath, '/\\');

    for ($i = 0; $i < $depth; $i++) {
        $path .= DIRECTORY_SEPARATOR . $sid[$i];
    }

    return $path . DIRECTORY_SEPARATOR . 'sess_' . $sid;
}

// ==================================================
// OPEN SESSION
// ==================================================

function openSession(string $sid): bool
{
    if (!validSid($sid)) {
        return false;
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    session_id($sid);

    return @session_start();
}

// ==================================================
// DESTROY SESSION
// ==================================================

function destroySession(string $sid): bool
{
    try {

        if (!openSession($sid)) {
            return false;
        }

        $_SESSION = [];

        return session_destroy();

    } catch (Throwable $e) {

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        error_log('[CHAT DESTROY] ' . $e->getMessage());

        return false;
    }
}

// ==================================================
// DELETE SESSION
// ==================================================

function deleteSession(PDO $db, int $userId, string $sid): bool
{
    global $registry;

    if (!destroySession($sid)) {
        return false;
    }

    $stmt = $db->prepare("
        DELETE FROM monitor_chat_sessions
        WHERE user_id = ? AND session_id = ?
    ");

    $stmt->execute([$userId, $sid]);

    unset($registry[$userId][$sid]);

    if (empty($registry[$userId])) {
        unset($registry[$userId]);
    }

    return true;
}

// ==================================================
// RESTORE SESSION FROM RAM
// ==================================================

function restoreSession(string $sid, array $data): bool
{
    if (!openSession($sid)) {
        return false;
    }

    $_SESSION = $data;

    return session_write_close();
}

// ==================================================
// SYNCHRONIZATION
// ==================================================

function syncSessions(PDO $db): void
{
    global $registry;

    $start = microtime(true);

    $updated = 0;
    $restored = 0;
    $deleted = 0;
    $errors = 0;

    echo PHP_EOL;
    echo 'SYNC ' . date('Y-m-d H:i:s') . PHP_EOL;

    // Берём зарегистрированные сессии.
    $stmt = $db->query("
        SELECT user_id, session_id, updated_at
        FROM monitor_chat_sessions
    ");

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $seen = [];

    foreach ($rows as $row) {

        heartbeat();

        $userId = (int)$row['user_id'];
        $sid = (string)$row['session_id'];

        if (!validSid($sid)) {
            continue;
        }

        $key = $userId . ':' . $sid;
        $seen[$key] = true;

        try {

            // --------------------------------------
            // EXPIRED: СТАРШЕ ОДНОГО МЕСЯЦА
            // --------------------------------------

            $updatedAt = strtotime((string)$row['updated_at']);

            if (
                $updatedAt === false ||
                $updatedAt < strtotime('-1 month')
            ) {

                if (deleteSession($db, $userId, $sid)) {
                    $deleted++;
                } else {
                    $errors++;
                }

                continue;
            }

            // --------------------------------------
            // RAM DATA
            // --------------------------------------

            $ramData = $registry[$userId][$sid]['session_data'] ?? null;

            // --------------------------------------
            // ПРОВЕРЯЕМ НАЛИЧИЕ ФАЙЛА PHP SESSION
            // --------------------------------------

            $sessionPath = getSessionPath($sid);

            $sessionExists = $sessionPath !== null
                ? is_file($sessionPath)
                : null;

            // --------------------------------------
            // ОТКРЫВАЕМ PHP SESSION
            // --------------------------------------

            if (!openSession($sid)) {
                $errors++;
                continue;
            }

            $currentData = $_SESSION;

            // --------------------------------------
            // PHP SESSION УДАЛЕНА / ОПУСТОШЕНА
            // --------------------------------------

            if (
                empty($currentData) &&
                is_array($ramData) &&
                !empty($ramData)
            ) {

                // Восстанавливаем полную сессию из RAM.
                $currentData = $ramData;

                $_SESSION = $currentData;

                if (!session_write_close()) {
                    $errors++;
                    continue;
                }

                $keys = $currentData['chat_keys'] ?? [];

                $registry[$userId][$sid] = [
                    'session_data' => $currentData,
                    'chat_keys' => $keys,
                    'last_sync' => time()
                ];

                $restored++;
                continue;
            }

            // --------------------------------------
            // АКТУАЛИЗАЦИЯ CHAT_KEYS
            // --------------------------------------

            $currentKeys = $currentData['chat_keys'] ?? null;
            $ramKeys = $registry[$userId][$sid]['chat_keys'] ?? null;

            if (
                (!is_array($currentKeys) || empty($currentKeys)) &&
                is_array($ramKeys) &&
                !empty($ramKeys)
            ) {
                $currentData['chat_keys'] = $ramKeys;
            }

            // --------------------------------------
            // НЕТ КЛЮЧЕЙ НИ В PHP, НИ В RAM
            // --------------------------------------

            $keys = $currentData['chat_keys'] ?? null;

            if (!is_array($keys) || empty($keys)) {

                session_write_close();

                if (deleteSession($db, $userId, $sid)) {
                    $deleted++;
                } else {
                    $errors++;
                }

                continue;
            }

            // --------------------------------------
            // СОХРАНЯЕМ В RAM
            // --------------------------------------

            $registry[$userId][$sid] = [
                'session_data' => $currentData,
                'chat_keys' => $keys,
                'last_sync' => time()
            ];

            // --------------------------------------
            // ПРОДЛЕВАЕМ PHP SESSION
            // --------------------------------------

            $_SESSION = $currentData;

            if (!session_write_close()) {
                $errors++;
                continue;
            }

            $updated++;

        } catch (Throwable $e) {

            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }

            $errors++;

            error_log(
                '[CHAT SYNC] User: ' . $userId .
                ' SID: ' . $sid .
                ' Error: ' . $e->getMessage()
            );
        }
    }

    // ------------------------------------------
    // УДАЛЯЕМ ИЗ RAM ЗАПИСИ, КОТОРЫХ НЕТ В БД
    // ------------------------------------------

    foreach ($registry as $userId => $sessions) {

        foreach ($sessions as $sid => $data) {

            if (!isset($seen[$userId . ':' . $sid])) {
                unset($registry[$userId][$sid]);
            }
        }

        if (empty($registry[$userId])) {
            unset($registry[$userId]);
        }
    }

    // ------------------------------------------
    // STATISTICS
    // ------------------------------------------

    $total = 0;

    foreach ($registry as $sessions) {
        $total += count($sessions);
    }

    echo "Обновлено: {$updated}" . PHP_EOL;
    echo "Восстановлено: {$restored}" . PHP_EOL;
    echo "Удалено: {$deleted}" . PHP_EOL;
    echo "Ошибок: {$errors}" . PHP_EOL;
    echo "Сессий в RAM: {$total}" . PHP_EOL;
    echo "RAM: " . round(memory_get_usage(true) / 1048576, 2) . " MB" . PHP_EOL;
    echo "RAM peak: " . round(memory_get_peak_usage(true) / 1048576, 2) . " MB" . PHP_EOL;
    echo "Время: " . round(microtime(true) - $start, 2) . " сек." . PHP_EOL;

    heartbeat();
}

// ==================================================
// MAIN LOOP
// ==================================================

echo "CHAT SESSIONS DAEMON STARTED" . PHP_EOL;
echo "PID: " . getmypid() . PHP_EOL;
echo "Memory limit: " . ini_get('memory_limit') . PHP_EOL;

$lastSync = 0;
$lastHeartbeat = 0;

while (true) {

    $now = time();

    if ($now - $lastHeartbeat >= HEARTBEAT_INTERVAL) {
        heartbeat();
        $lastHeartbeat = $now;
    }

    if ($now - $lastSync >= SYNC_INTERVAL) {

        try {
            syncSessions($db);
        } catch (Throwable $e) {
            error_log('[CHAT DAEMON] ' . $e->getMessage());
            echo 'ERROR: ' . $e->getMessage() . PHP_EOL;
        }

        $lastSync = time();
    }

    sleep(1);
}
