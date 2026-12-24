<?php
declare(strict_types=1);
require __DIR__ . '/auth.php';

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    $user = (string)($_POST['username'] ?? '');
    $pass = (string)($_POST['password'] ?? '');

    if (hash_equals(MONITOR_ADMIN_USER, $user) && password_verify($pass, MONITOR_ADMIN_PASSWORD_HASH)) {
        session_regenerate_id(true);
        $_SESSION['monitor_admin'] = true;
        header('Location: index.php');
        exit;
    }

    $error = 'Неверный логин или пароль';
}

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}

if (!admin_logged_in()):
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Мониторинг работоспособности сайта <?= htmlspecialchars($_SERVER['HTTP_HOST'], ENT_QUOTES, 'UTF-8') ?> — вход</title>
<link rel="icon" type="image/png" href="/modules/iznanochka_mira.ico">
<link rel="stylesheet" href="style.css">
</head>
<body class="login-page">
<form class="login-box" method="post">
<h1>Мониторинг работоспособности сайта <?= htmlspecialchars($_SERVER['HTTP_HOST'], ENT_QUOTES, 'UTF-8') ?></h1>
<?php if ($error): ?><p class="error"><?=htmlspecialchars($error)?></p><?php endif; ?>
<label>Логин<input name="username" required autocomplete="username"></label>
<label>Пароль<input type="password" name="password" required autocomplete="current-password"></label>
<button name="login" value="1">Войти</button>
</form>
</body>
</html>
<?php
exit;
endif;

$db = monitor_db();

/* Сохранение данных клиента */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_identity') {
    header('Content-Type: application/json; charset=utf-8');

    $visitorId = (int)($_POST['visitor_id'] ?? 0);
    $userIdRaw = trim((string)($_POST['user_id'] ?? ''));
    $userEmail = trim((string)($_POST['user_email'] ?? ''));
    $userStatus = trim((string)($_POST['user_status'] ?? ''));

    if ($visitorId <= 0) {
        echo json_encode(['ok' => false, 'error' => 'Некорректный ID посетителя']);
        exit;
    }

    if ($userIdRaw !== '' && !ctype_digit($userIdRaw)) {
        echo json_encode(['ok' => false, 'error' => 'user_id должен быть числом']);
        exit;
    }

    $userId = $userIdRaw === '' ? 0 : (int)$userIdRaw;
    $userEmail = mb_substr($userEmail, 0, 255);
    $userStatus = mb_substr($userStatus, 0, 255);

    $stmt = $db->prepare("
        UPDATE monitor_visitors
        SET user_id = ?, user_email = ?, user_status = ?
        WHERE id = ?
    ");
    $stmt->execute([$userId, $userEmail !== '' ? $userEmail : null, $userStatus !== '' ? $userStatus : null, $visitorId]);

    echo json_encode([
        'ok' => true,
        'user_id' => $userId,
        'user_email' => $userEmail,
        'user_status' => $userStatus
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

$q = trim((string)($_GET['q'] ?? ''));
$showBots = (($_GET['bots'] ?? '') === '1');
$botMonthOnly = $showBots && (($_GET['bot_month'] ?? '') === '1');

$perPage = 10;
$page = max(1, (int)($_GET['page'] ?? 1));

/*
 * Посетитель считается ботом, если у него нет ни одного посещения
 * и суммарное время присутствия равно нулю.
 */
$baseFrom = "
    FROM monitor_visitors v
    LEFT JOIN (
        SELECT
            visitor_id,
            COUNT(*) AS visits_count,
            COALESCE(SUM(active_seconds), 0) AS total_seconds
        FROM monitor_visits
        GROUP BY visitor_id
    ) s ON s.visitor_id = v.id
";


/////////////////////////////////////////////
$cookieLifetime = 31536000;
$cookieSecure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

/*
 * Границы текущего месяца с учётом смещения Владивостока.
 * В базе даты хранятся в UTC.
 */
$monthStart = (new DateTimeImmutable('first day of this month 00:00:00'))
    ->modify("-{$TIME_OFFSET_HOURS} hours")
    ->format('Y-m-d H:i:s');

$nextMonthStart = (new DateTimeImmutable('first day of next month 00:00:00'))
    ->modify("-{$TIME_OFFSET_HOURS} hours")
    ->format('Y-m-d H:i:s');

/*
 * Последний ID обычного посетителя по всей базе.
 */
$lastVisitorStmt = $db->query("
    SELECT COALESCE(MAX(v.id), 0)
    " . $baseFrom . "
    WHERE COALESCE(s.visits_count, 0) > 0
      AND COALESCE(s.total_seconds, 0) > 0
");

$lastVisitorId = (int)$lastVisitorStmt->fetchColumn();

/*
 * Последний ID бота за текущий месяц по всей базе.
 */
$lastBotStmt = $db->prepare("
    SELECT COALESCE(MAX(v.id), 0)
    " . $baseFrom . "
    WHERE (
        COALESCE(s.visits_count, 0) = 0
        OR COALESCE(s.total_seconds, 0) = 0
    )
      AND v.last_activity >= ?
      AND v.last_activity < ?
");

$lastBotStmt->execute([$monthStart, $nextMonthStart]);

$lastBotId = (int)$lastBotStmt->fetchColumn();

/*
 * Предыдущие контрольные ID.
 * При первом открытии устанавливаем текущие ID,
 * чтобы счётчики начинались с нуля.
 */
$previousVisitorId = isset($_COOKIE['monitor_last_visitor_id'])
    ? (int)$_COOKIE['monitor_last_visitor_id']
    : $lastVisitorId;

$previousBotId = isset($_COOKIE['monitor_last_bot_id'])
    ? (int)$_COOKIE['monitor_last_bot_id']
    : $lastBotId;

/*
 * Разница ID с предыдущего запроса.
 */
$newVisitorsStmt = $db->prepare("
    SELECT COUNT(*)
    " . $baseFrom . "
    WHERE v.id > ?
      AND COALESCE(s.visits_count, 0) > 0
      AND COALESCE(s.total_seconds, 0) > 0
");
$newVisitorsStmt->execute([$previousVisitorId]);
$newVisitorsCount = (int)$newVisitorsStmt->fetchColumn();

$newBotsStmt = $db->prepare("
    SELECT COUNT(*)
    " . $baseFrom . "
    WHERE v.id > ?
      AND (
          COALESCE(s.visits_count, 0) = 0
          OR COALESCE(s.total_seconds, 0) = 0
      )
      AND v.last_activity >= ?
      AND v.last_activity < ?
");
$newBotsStmt->execute([$previousBotId, $monthStart, $nextMonthStart]);
$newBotsCount = (int)$newBotsStmt->fetchColumn();

/*
 * Сохраняем новые контрольные ID при каждом GET-запросе.
 * Не зависит от номера страницы пагинации.
 */
if ($_SERVER['REQUEST_METHOD'] === 'GET' and !isset($_GET['q'])) {

	if(!isset($_GET['bots']) and !isset($_GET['bot_month'])){
    setcookie(
        'monitor_last_visitor_id',
        (string)$lastVisitorId,
        time() + $cookieLifetime,
        '/',
        '',
        $cookieSecure,
        true
    );
	}
if(isset($_GET['bots']) and isset($_GET['bot_month'])){
    setcookie(
        'monitor_last_bot_id',
        (string)$lastBotId,
        time() + $cookieLifetime,
        '/',
        '',
        $cookieSecure,
        true
    );
}
}

$where = [];
$params = [];

if ($showBots) {
    // Боты: хотя бы один показатель равен нулю.
    $where[] = "(COALESCE(s.visits_count, 0) = 0 OR COALESCE(s.total_seconds, 0) = 0)";
} else {
    // Общий список: оба показателя должны быть больше нуля.
    $where[] = "(COALESCE(s.visits_count, 0) > 0 AND COALESCE(s.total_seconds, 0) > 0)";
}

if ($botMonthOnly) {
    $where[] = "v.last_activity >= ? AND v.last_activity < ?";
    $params[] = $monthStart;
    $params[] = $nextMonthStart;
}

if ($q !== '') {
    if (ctype_digit($q)) {
        $where[] = "(v.id = ? OR v.user_id = ?)";
        $params[] = (int)$q;
        $params[] = (int)$q;
    } else {
        $where[] = "(
            v.os LIKE ?
            OR v.device LIKE ?
            OR v.user_email LIKE ?
            OR v.last_url LIKE ?
            OR EXISTS (
                SELECT 1
                FROM monitor_visits mv
                WHERE mv.visitor_id = v.id
                  AND (
                    mv.url LIKE ?
                    OR mv.http_referer LIKE ?
                  )
            )
        )";

        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like, $like, $like);
    }
}

$whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

if ($showBots) {

    // Основной источник — monitor_visits.
    // Резервный — monitor_visitors.last_url, если у бота нет записей в monitor_visits.
    $botRequestWhere = "
        WHERE (
            COALESCE(bs.visits_count, 0) = 0
            OR COALESCE(bs.total_seconds, 0) = 0
        )
        AND req.url <> ''
    ";

    $botRequestParams = [];

    // Только текущий месяц
    if ($botMonthOnly) {
        $botRequestWhere .= " AND req.request_at >= ? AND req.request_at < ?";
        $botRequestParams[] = $monthStart;
        $botRequestParams[] = $nextMonthStart;
    }

    // Поиск
    if ($q !== '') {
        $botRequestWhere .= " AND (
            req.url LIKE ?
            OR req.page_title LIKE ?
            OR req.http_referer LIKE ?
            OR v.browser LIKE ?
            OR v.os LIKE ?
            OR v.device LIKE ?
        )";

        $like = '%' . $q . '%';
        array_push(
            $botRequestParams,
            $like, $like, $like, $like, $like, $like
        );
    }

    $botFrom = "
        FROM (
            /* Все обращения из истории */
            SELECT
                mv.visitor_id,
                mv.url,
                mv.page_title,
                mv.http_referer,
                mv.started_at AS request_at
            FROM monitor_visits mv
            WHERE mv.url <> ''

            UNION ALL

            /* Последний URL посетителей без истории обращений */
            SELECT
                v0.id AS visitor_id,
                v0.last_url AS url,
                v0.last_title AS page_title,
                NULL AS http_referer,
                v0.last_activity AS request_at
            FROM monitor_visitors v0
            WHERE v0.last_url <> ''
              AND NOT EXISTS (
                  SELECT 1
                  FROM monitor_visits mv0
                  WHERE mv0.visitor_id = v0.id
              )
        ) req

        INNER JOIN monitor_visitors v
            ON v.id = req.visitor_id

        LEFT JOIN (
            SELECT
                visitor_id,
                COUNT(*) AS visits_count,
                COALESCE(SUM(active_seconds), 0) AS total_seconds
            FROM monitor_visits
            GROUP BY visitor_id
        ) bs ON bs.visitor_id = v.id

        $botRequestWhere
    ";

    // Количество уникальных страниц
    $countStmt = $db->prepare("
        SELECT COUNT(*)
        FROM (
            SELECT req.url
            $botFrom
            GROUP BY req.url
        ) bot_pages
    ");

    $countStmt->execute($botRequestParams);
    $totalVisitors = (int)$countStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($totalVisitors / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    // Список страниц
    $sql = "
        SELECT
            req.url AS page_url,
            MAX(req.request_at) AS last_request,
            COUNT(*) AS requests_count,
            MAX(NULLIF(req.page_title, '')) AS page_title,
            MAX(CONCAT_WS(' · ',
                NULLIF(v.device, ''),
                NULLIF(v.os, ''),
                NULLIF(v.browser, '')
            )) AS browser_info

        $botFrom

        GROUP BY req.url
        ORDER BY MAX(req.request_at) DESC
        LIMIT " . (int)$perPage . " OFFSET " . (int)$offset;

    $stmt = $db->prepare($sql);
    $stmt->execute($botRequestParams);
    $visitors = $stmt->fetchAll(PDO::FETCH_ASSOC);

} else {
    $countStmt = $db->prepare("SELECT COUNT(*) " . $baseFrom . $whereSql);
    $countStmt->execute($params);
    $totalVisitors = (int)$countStmt->fetchColumn();

    $totalPages = max(1, (int)ceil($totalVisitors / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $sql = "
        SELECT
            v.*,
            COALESCE(s.visits_count, 0) AS visits_count,
            COALESCE(s.total_seconds, 0) AS total_seconds
        " . $baseFrom . $whereSql . "
        ORDER BY v.last_activity DESC
        LIMIT " . (int)$perPage . " OFFSET " . (int)$offset;

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $visitors = $stmt->fetchAll();
}
/* Подсчёт JSON-файлов ошибок посетителя во всех его визитах. */
function monitor_count_visitor_errors(int $visitorId): int
{
    if ($visitorId <= 0) {
        return 0;
    }

    $dir = dirname(__DIR__) . '/errors/' . $visitorId;

    if (!is_dir($dir)) {
        return 0;
    }

    $count = 0;

    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $dir,
                FilesystemIterator::SKIP_DOTS
            )
        );

        foreach ($iterator as $file) {
            if (
                $file->isFile()
                && strtolower($file->getExtension()) === 'json'
            ) {
                $count++;
            }
        }
    } catch (Throwable $e) {
        return 0;
    }

    return $count;
}

if (!$showBots) {
    foreach ($visitors as &$visitor) {
        $visitor['error_count'] = monitor_count_visitor_errors((int)$visitor['id']);
    }
    unset($visitor);
}

$matchedPages = [];

if (!$showBots && $q !== '' && !ctype_digit($q) && $visitors) {
    $visitorIds = array_map('intval', array_column($visitors, 'id'));
    $placeholders = implode(',', array_fill(0, count($visitorIds), '?'));
    $like = '%' . $q . '%';

    $matchStmt = $db->prepare("
        SELECT
            mv.visitor_id,
            (
                SELECT COUNT(*)
                FROM monitor_visits mv2
                WHERE mv2.visitor_id = mv.visitor_id
                  AND (
                    mv2.started_at > mv.started_at
                    OR (
                        mv2.started_at = mv.started_at
                        AND mv2.id > mv.id
                    )
                  )
            ) AS position_number
        FROM monitor_visits mv
        WHERE mv.visitor_id IN ($placeholders)
          AND (mv.url LIKE ? OR mv.url LIKE ?)
        ORDER BY mv.started_at DESC, mv.id DESC
    ");

    $matchStmt->execute(array_merge($visitorIds, [$like, $like]));

    foreach ($matchStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $visitorId = (int)$item['visitor_id'];
        $historyPage = (int)floor((int)$item['position_number'] / 10) + 1;

        if (!isset($matchedPages[$visitorId])) {
            $matchedPages[$visitorId] = [
                'count' => 0,
                'pages' => []
            ];
        }

        $matchedPages[$visitorId]['count']++;
        $matchedPages[$visitorId]['pages'][$historyPage] = true;
    }
}

/*
 * Количество ботов за текущий месяц.
 */
$botCountSql = "
    SELECT COUNT(*)
    " . $baseFrom . "
    WHERE (
        COALESCE(s.visits_count, 0) = 0
        OR COALESCE(s.total_seconds, 0) = 0
    )
      AND v.last_activity >= ?
      AND v.last_activity < ?
";

$botCountStmt = $db->prepare($botCountSql);
$botCountStmt->execute([$monthStart, $nextMonthStart]);
$botsThisMonth = (int)$botCountStmt->fetchColumn();

////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////////

function page_url(int $pageNumber): string {
    $query = $_GET;
    $query['page'] = $pageNumber;
    return 'index.php?' . http_build_query($query);
}

function h($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function display_time($value): string {
    global $TIME_OFFSET_HOURS;

    $value = (string)$value;

    if ($value === '') {
        return '';
    }

    try {
        $now = new DateTimeImmutable();
        $date = (new DateTimeImmutable($value))
            ->modify("+{$TIME_OFFSET_HOURS} hours");

        // Текущая дата с учётом смещения Владивостока.
        $today = $now->modify("+{$TIME_OFFSET_HOURS} hours")->format('Y-m-d');

        $dateOnly = $date->format('Y-m-d');

        $todayDate = new DateTimeImmutable($today);
        $visitDate = new DateTimeImmutable($dateOnly);

        $days = (int)$todayDate->diff($visitDate)->format('%r%a');

        if ($days === 0) {
            $label = 'Сегодня';
        } elseif ($days === -1) {
            $label = 'Вчера';
        } elseif ($days === -2) {
            $label = 'Позавчера';
        } elseif ($days >= -7 && $days <= -3) {
            $number = abs($days);
            $label = $number . ' ' . ($number <= 4 ? 'дня' : 'дней') . ' назад';
        } else {
            return $date->format('Y-m-d H:i:s');
        }

        return $label . ', ' . $date->format('H:i:s');

    } catch (Throwable $e) {
        return $value;
    }
}

function duration(int $seconds): string {
    if ($seconds < 60) return $seconds . ' сек.';

    $m = intdiv($seconds, 60);
    $s = $seconds % 60;

    if ($m < 60) return $m . ' мин. ' . $s . ' сек.';

    return intdiv($m, 60) . ' ч. ' . ($m % 60) . ' мин.';
}
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Мониторинг работоспособности сайта <?= htmlspecialchars($_SERVER['HTTP_HOST'], ENT_QUOTES, 'UTF-8') ?></title>
<link rel="icon" type="image/png" href="/modules/iznanochka_mira.ico">
<link rel="stylesheet" href="style.css">
</head>
<body>

<header class="topbar">
<strong><svg xmlns="http://www.w3.org/2000/svg" width="22" height="22"
     viewBox="0 0 24 24" fill="none" stroke="currentColor"
     stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
    <rect x="3" y="3" width="18" height="15" rx="2"/>
    <path d="M7 11h2l2-4 3 8 2-4h2"/>
    <path d="M8 21h8M12 18v3"/>
</svg> Мониторинг работоспособности сайта <?= htmlspecialchars($_SERVER['HTTP_HOST'], ENT_QUOTES, 'UTF-8') ?></strong>
<nav><a href="?logout=1">Выйти</a></nav>
</header>

<main class="wrap">

<form class="search" method="get">
<input name="q" value="<?=h($q)?>" placeholder="ID профиля, email профиля, адрес страницы или источник запроса">
<?php if ($showBots): ?><input type="hidden" name="bots" value="1"><?php endif; ?>
<?php if ($botMonthOnly): ?><input type="hidden" name="bot_month" value="1"><?php endif; ?>
<button>Найти</button>
<a href="index.php">Сбросить</a>
</form>

<div class="meta">
    <?= !$showBots ? 'Посетителей' : 'Страниц ботов' ?> в выборке:
    <?=number_format($totalVisitors, 0, ',', ' ')?>
    · Страница <?= $page ?> из <?= $totalPages ?>

    <a class="<?= !$showBots ? 'active' : '' ?>" href="index.php">
        Все посетители
        <?php if ($newVisitorsCount > 0): ?>
            <span class="new-count">+<?=number_format($newVisitorsCount, 0, ',', ' ')?></span>
        <?php endif; ?>
    </a>

    <a href="index.php?bots=1&bot_month=1"
       class="<?= $botMonthOnly ? 'active' : '' ?>">
        Боты за текущий месяц
        <?php if ($newBotsCount > 0): ?>
            <span class="new-count">+<?=number_format($newBotsCount, 0, ',', ' ')?></span>
        <?php endif; ?>
    </a>

    <a href="index.php?bots=1"
       class="<?= $showBots && !$botMonthOnly ? 'active' : '' ?>">
        Все боты
    </a>
</div>

<div class="table-wrap">
<table>
<thead>
<tr>
<?php if ($showBots): ?>
    <th>Последнее посещение</th>
    <th>Страница</th>
    <th>Запросов</th>
    <th style="text-align:right;padding-right:25px;">Подробности</th>
<?php else: ?>
    <th>Последнее присутствие</th>
    <th>Посетитель</th>
    <th>Последняя страница</th>
    <th>Всего запросов</th>
    <th>Активности</th>
    <th>Ошибок</th>
    <th style="text-align: right; padding-right: 25px;">Подробности</th>
<?php endif; ?>
</tr>
</thead>
<tbody>

<?php if ($showBots): ?>
    <?php foreach ($visitors as $v): ?>
    <tr>
        <td><?= h(display_time($v['last_request'])) ?></td>
        <td class="url">
            <a href="<?= h($v['page_url']) ?>" target="_blank" rel="noopener"><?= h($v['page_title'] ?: $v['page_url']) ?></a>
            <?php if (!empty($v['page_title']) && $v['page_title'] !== $v['page_url']): ?>
                <small><?= h($v['page_url']) ?></small>
            <?php endif; ?>
        </td>
        <td><?= (int)$v['requests_count'] ?></td>
        <td>
            <div class="history-actions">
                <button class="expand history-main-btn"
                    type="button"
                    data-id="<?= h(hash('sha256', $v['page_url'])) ?>"
                    data-url="<?= h($v['page_url']) ?>"
                    aria-expanded="false">История</button>
            </div>
        </td>
    </tr>
    <tr class="history-row" id="history-<?= h(hash('sha256', $v['page_url'])) ?>" hidden>
        <td colspan="5"><div class="history-content">Загрузка…</div></td>
    </tr>
    <?php endforeach; ?>
<?php else: ?>
    <?php foreach ($visitors as $v): ?>
    <?php $hasIdentity = trim((string)$v['user_email']) !== ''; ?>
    <tr<?php
        $prevId = (!isset($_GET['bots']) && !isset($_GET['bot_month'])) ? $previousVisitorId : false;
        if ($prevId && $v['id'] > $prevId) echo ' style="background: #d1fae5;"';
    ?>>
    <?php $lastActivityTime = strtotime($v['last_activity']); $diff = abs(time() - $lastActivityTime); ?>
    <td <?= $diff <= 10 ? 'style="color:#00c853;font-weight:600;" title="Недавний сеанс"' : '' ?>><?= h(display_time($v['last_activity'])) ?></td>
    <td>
        <button type="button" class="identity-edit"
            data-visitor-id="<?= (int)$v['id'] ?>"
            data-user-id="<?= (int)$v['user_id'] ?>"
            data-user-email="<?= h($v['user_email']) ?>"
            data-user-status="<?= h($v['user_status']) ?>"
            title="Нажмите, чтобы изменить данные посетителя">
            <?php if ($hasIdentity): ?>
                <span class="identity-name">
                    <?= h($v['user_email']) ?>
                    <?php if (trim((string)$v['user_status']) !== ''): ?>
                        <span class="identity-status">(ID: <?= (int)$v['user_id'] ?> / <?= h($v['user_status']) ?>)</span>
                    <?php endif; ?>
                </span>
                <small><?= h($v['device']) ?> · <?= h($v['os']) ?> · <?= h($v['browser']) ?></small>
            <?php else: ?>
                <span class="no-identity-name">Без авторизации №<?= sprintf('%03d', (int)$v['id']) ?></span>
                <small><?= h($v['device']) ?> · <?= h($v['os']) ?> · <?= h($v['browser']) ?></small>
            <?php endif; ?>
        </button>
    </td>
    <td class="url">
        <a href="<?= h($v['last_url']) ?>" target="_blank" rel="noopener"><?= h($v['last_title'] ?: $v['last_url']) ?></a>
        <?php if (!empty($v['last_title']) && $v['last_title'] !== $v['last_url']): ?><small><?= h($v['last_url']) ?></small><?php endif; ?>
    </td>
    <td><?= (int)$v['visits_count'] > 0 ? (int)$v['visits_count'] : 1 ?></td>
    <td><?= h(duration((int)$v['total_seconds'])) ?></td>
    <td><?= (int)$v['error_count'] > 0 ? (int)$v['error_count'] : 'Нет' ?></td>
    <td>
        <?php if ($v['visits_count'] > 0): ?>
        <div class="history-actions">
            <button class="expand history-main-btn" type="button" data-id="<?= (int)$v['id'] ?>" aria-expanded="false">История</button>
            <?php if (!empty($matchedPages[(int)$v['id']])): ?>
            <div class="history-found">
                <button type="button" class="history-main-btn history-found-toggle" aria-expanded="false">
                    <span>Найдено</span><strong><?= (int)$matchedPages[(int)$v['id']]['count'] ?></strong>
                </button>
                <div class="history-found-pages" hidden>
                    <?php foreach (array_keys($matchedPages[(int)$v['id']]['pages']) as $historyPage): ?>
                    <button type="button" class="matched-history-page"
                        data-id="<?= (int)$v['id'] ?>" data-page="<?= (int)$historyPage ?>"
                        data-query="<?= h($q) ?>">Стр. <?= (int)$historyPage ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </td>
    </tr>
    <tr class="history-row" id="history-<?= (int)$v['id'] ?>" hidden><td colspan="7"><div class="history-content">Загрузка…</div></td></tr>
    <?php endforeach; ?>
<?php endif; ?>

<?php if (!$visitors): ?>
<tr><td colspan="<?= $showBots ? 5 : 7 ?>" class="empty">Ничего не найдено.</td></tr>
<?php endif; ?>

</tbody>
</table>
</div>

<?php if ($totalPages > 1): ?>
<nav class="main-pagination" aria-label="Страницы списка посетителей">
    <?php if ($page > 1): ?>
        <a href="<?=h(page_url(1))?>">« Первая</a>
        <a href="<?=h(page_url($page - 1))?>">← Назад</a>
    <?php endif; ?>

    <?php
    $rangeStart = max(1, $page - 3);
    $rangeEnd = min($totalPages, $page + 3);
    for ($p = $rangeStart; $p <= $rangeEnd; $p++):
    ?>
        <?php if ($p === $page): ?>
            <span class="current"><?= $p ?></span>
        <?php else: ?>
            <a href="<?=h(page_url($p))?>"><?= $p ?></a>
        <?php endif; ?>
    <?php endfor; ?>

    <?php if ($page < $totalPages): ?>
        <a href="<?=h(page_url($page + 1))?>">Вперёд →</a>
        <a href="<?=h(page_url($totalPages))?>">Последняя »</a>
    <?php endif; ?>
</nav>
<?php endif; ?>
</main>

<script>
var TIME_OFFSET_HOURS = <?= json_encode($TIME_OFFSET_HOURS) ?>;
var historySearchQueries = {};

/* Редактирование user */
document.querySelectorAll('.identity-edit').forEach(function(btn) {
    btn.addEventListener('click', function() {
        var visitorId = this.dataset.visitorId;
        var userId = this.dataset.userId || '';
        var userEmail = this.dataset.userEmail || '';
        var userStatus = this.dataset.userStatus || '';

        var newUserId = prompt('ID посетителя (оставьте пустым, если отсутствует):', userId);
        if (newUserId === null) return;

        newUserId = newUserId.trim();

        if (newUserId !== '' && !/^\d+$/.test(newUserId)) {
            alert('ID посетителя должен содержать только цифры');
            return;
        }

        var newUserEmail = prompt('Email посетителя:', userEmail);
        if (newUserEmail === null) return;

        var newUserstatus = prompt('Статус посетителя:', userStatus);
        if (newUserstatus === null) return;

        var form = new URLSearchParams();
        form.append('action', 'update_identity');
        form.append('visitor_id', visitorId);
        form.append('user_id', newUserId);
        form.append('user_email', newUserEmail.trim());
        form.append('user_status', newUserstatus.trim());

        fetch('index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'},
            body: form.toString()
        })
        .then(function(r) {
            if (!r.ok) throw new Error();
            return r.json();
        })
        .then(function(data) {
            if (!data.ok) {
                alert(data.error || 'Ошибка сохранения');
                return;
            }

            location.reload();
        })
        .catch(function() {
            alert('Не удалось сохранить данные');
        });
    });
});

/* Открытие и закрытие истории */
document.querySelectorAll('.expand').forEach(function(btn) {
    btn.addEventListener('click', function() {
        var id = this.dataset.id;
        var row = document.getElementById('history-' + id);
        var expanded = this.getAttribute('aria-expanded') === 'true';

        if (expanded) {
            row.hidden = true;
            this.setAttribute('aria-expanded', 'false');
            return;
        }

        // Закрываем все остальные истории
        document.querySelectorAll('.expand[aria-expanded="true"]').forEach(function(otherBtn) {
            var otherId = otherBtn.dataset.id;
            var otherRow = document.getElementById('history-' + otherId);

            if (otherRow) otherRow.hidden = true;

            otherBtn.setAttribute('aria-expanded', 'false');
        });

        // Открываем выбранную историю
        row.hidden = false;
        this.setAttribute('aria-expanded', 'true');

        delete historySearchQueries[id];
        loadHistory(id, 1);
    });
});

/* Нажатие на найденную страницу */
document.addEventListener('click', function(e) {
    var btn = e.target.closest('.matched-history-page');

    if (!btn) return;

    var foundBlock = e.target.closest('.history-found');

if (foundBlock) {
    var toggle = foundBlock.querySelector('.history-found-toggle');
    var pages = foundBlock.querySelector('.history-found-pages');

    pages.hidden = true;
    toggle.setAttribute('aria-expanded', 'false');
}

    var id = btn.dataset.id;
    var page = parseInt(btn.dataset.page, 10);
    var query = (btn.dataset.query || '').trim();

    var row = document.getElementById('history-' + id);
    var mainButton = document.querySelector(
        '.history-main-btn[data-id="' + id + '"]'
    );

    if (!row || !mainButton) return;

    historySearchQueries[id] = query.toLowerCase();

    row.hidden = false;
    mainButton.setAttribute('aria-expanded', 'true');

    loadHistory(id, page);

});

/* Переключение страниц истории */
document.addEventListener('click', function(e) {
    var btn = e.target.closest('.history-pagination button[data-page]');

    if (!btn || btn.disabled) return;

    var row = btn.closest('.history-row');
    if (!row) return;

    var id = row.id.replace('history-', '');
    var page = parseInt(btn.dataset.page, 10);

    loadHistory(id, page);
});

/* Подсветка найденных посещений */
function highlightHistoryMatches(id) {
    var row = document.getElementById('history-' + id);
    var query = historySearchQueries[id];

    if (!row || !query) return;

    row.querySelectorAll('.inner tbody tr').forEach(function(item) {
        var text = item.textContent.toLowerCase();

        var links = Array.from(item.querySelectorAll('a'))
            .map(function(a) {
                return (a.href + ' ' + a.textContent).toLowerCase();
            })
            .join(' ');

        var matched = text.includes(query) || links.includes(query);

        item.classList.toggle('search-match', matched);
    });
}

/* Загрузка страницы истории */
function loadHistory(id, page) {
    var row = document.getElementById('history-' + id);
    var box = row.querySelector('.history-content');

    
    box.textContent = 'Загрузка…';

    var botUrl = document.querySelector('.expand[data-id="' + id + '"]')?.dataset.url;
    var historyUrl = botUrl
        ? 'visitor.php?bot=1&url=' + encodeURIComponent(botUrl) + '&page=' + page + '<?= $botMonthOnly ? '&bot_month=1' : '' ?>'
        : 'visitor.php?id=' + encodeURIComponent(id) + '&page=' + page;

    fetch(historyUrl, {
        credentials: 'same-origin'
    })
    .then(function(r) {
        if (!r.ok) throw new Error();
        return r.json();
    })
    .then(function(data) {
        if (!data.visits) throw new Error();

        row.dataset.loaded = '1';
        row.dataset.page = data.page;

        if (!data.visits.length) {
            box.textContent = 'История посещений отсутствует';
            return;
        }

        var query = historySearchQueries[id] || '';

        if (data.bot_history) {
            var botHtml = '<table class="inner"><thead><tr>' +
                '<th>Запрос</th><th>Источник</th><th>Бот</th><th>Браузер</th>' +
                '</tr></thead><tbody>';

            botHtml += data.visits.map(function(v) {
                var source = v.http_referer
                    ? '<a target="_blank" rel="noopener" href="' + esc(v.http_referer) + '">' + esc(v.http_referer) + '</a>'
                    : '<span>Прямой вход</span>';

                return '<tr>' +
                    '<td>' + esc(shiftDisplayTime(v.started_at)) + '</td>' +
                    '<td class="url">' + source + '</td>' +
                    '<td>№' + v.visitor_id + '</td>' +
                    '<td>' + esc(v.browser_info || 'Unknown') + '</td>' +
                    '</tr>';
            }).join('');

            botHtml += '</tbody></table><div class="history-pagination">';
            if (data.total_pages > 1) {
                botHtml += '<button type="button" data-page="' + (data.page - 1) + '"' +
                    (data.page <= 1 ? ' disabled' : '') + '>← Назад</button>';
            }
            botHtml += '<span>Страница ' + data.page + ' из ' + data.total_pages +
                ' · Запросов: ' + data.total + '</span>';
            if (data.total_pages > 1) {
                botHtml += '<button type="button" data-page="' + (data.page + 1) + '"' +
                    (data.page >= data.total_pages ? ' disabled' : '') + '>Вперёд →</button>';
            }
            botHtml += '</div>';
            box.innerHTML = botHtml;
            return;
        }

        var html = '<table class="inner"><thead><tr>' +
            '<th>Запрос</th>' +
            '<th>Страница</th>' +
            '<th>Источник</th>' +
            '<th>Активность</th>' +
            '<th>Присутствие</th>' +
            '<th>Ошибки</th>' +
            '</tr></thead><tbody>';

        html += data.visits.map(function(v) {
            var source = v.http_referer
                ? '<a target="_blank" rel="noopener" href="' + esc(v.http_referer) + '">' + esc(v.http_referer) + '</a>'
                : '<span>Прямой вход</span>';

            var searchable = (
                String(v.url || '') + ' ' +
                String(v.http_referer || '') + ' ' +
                String(v.page_title || '')
            ).toLowerCase();

            var matched = query !== '' && searchable.includes(query);

            return '<tr class="' + (matched ? 'search-match' : '') + '">' +
                '<td>' + esc(shiftDisplayTime(v.started_at)) + '</td>' +
                '<td><a target="_blank" rel="noopener" href="' + esc(v.url) + '">' +
    esc(v.page_title && v.page_title !== v.url ? v.page_title : v.url) +
    '</a>' +
    (v.page_title && v.page_title !== v.url
        ? '<small>' + esc(v.url) + '</small>'
        : '') +
'</td>' +
                '<td class="url">' + source + '</td>' +
                '<td>' + fmt(v.active_seconds) + '</td>' +
                '<td' + (v.last_ping_diff <= 10 ? ' style="color:#00c853;font-weight:600;" title="Недавний сеанс - ' + esc(shiftDisplayTime(v.last_ping)) + '"': ' title="' + esc(shiftDisplayTime(v.last_ping)) + '"') +'>' + esc(shiftDisplayTime2(v.last_ping_time, v.started_at_time)) + '</td>' +
                '<td>' + (
    Array.isArray(v.errors) && v.errors.length
        ? v.errors.map(function (e) {
            return '<div class="visitor-error">' +
                '<strong>' + escapeErrorHtml(e.type) + '</strong><br>' +
                escapeErrorHtml(e.text) +
                (e.file ? '<br><small>' + escapeErrorHtml(e.file) +
                    (e.line ? ':' + escapeErrorHtml(e.line) : '') +
                    '</small>' : '') +
                '</div>';
        }).join('<hr>')
        : 'Отсутствуют'
    ) + '</td>' +
                '</tr>';
        }).join('');

        html += '</tbody></table>';

        html += '<div class="history-pagination">';

        if (data.total_pages > 1) {
            html += '<button type="button" data-page="' + (data.page - 1) + '"' +
                (data.page <= 1 ? ' disabled' : '') + '>← Назад</button>';
        }

        html += '<span>Страница ' + data.page + ' из ' + data.total_pages +
            ' · Запросов: ' + data.total + '</span>';

        if (data.total_pages > 1) {
            html += '<button type="button" data-page="' + (data.page + 1) + '"' +
                (data.page >= data.total_pages ? ' disabled' : '') + '>Вперёд →</button>';
        }

        html += '</div>';

        box.innerHTML = html;

        if (query) {
    box.querySelectorAll('.inner tbody tr').forEach(function(tr) {
        tr.querySelectorAll('td').forEach(function(td) {
            highlightText(td, query);
        });
    });
}

        highlightHistoryMatches(id);

scrollToVisitor(row);

    })
    .catch(function() {
        box.textContent = 'Не удалось загрузить историю';
    });



}

function escapeErrorHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, function (char) {
        return {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        }[char];
    });
}

function shiftDisplayTime2(lastPing, startedAt) {
    const seconds = Math.max(0, Math.floor(
        Number(lastPing) - Number(startedAt)
    ));
	

    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    const remaining = seconds % 60;

    const parts = [];

    if (hours > 0) parts.push(hours + ' ч.');
    if (minutes > 0) parts.push(minutes + ' мин.');
    if (remaining > 0 || parts.length === 0) parts.push(remaining + ' сек.');

    return parts.join(' ');
}

/* Экранирование HTML */
function esc(s) {
    return String(s || '').replace(/[&<>"']/g, function(c) {
        return {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#39;'
        }[c];
    });
}

/* Прибавление часов к дате */
function shiftDisplayTime(value) {
    value = String(value || '');

    if (!TIME_OFFSET_HOURS || !value) {
        return value;
    }

    var match = value.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})$/);

    if (!match) {
        return value;
    }

    var date = new Date(Date.UTC(
        Number(match[1]),
        Number(match[2]) - 1,
        Number(match[3]),
        Number(match[4]),
        Number(match[5]),
        Number(match[6])
    ));

    date.setUTCHours(date.getUTCHours() + TIME_OFFSET_HOURS);

    return date.getUTCFullYear() + '-' +
        String(date.getUTCMonth() + 1).padStart(2, '0') + '-' +
        String(date.getUTCDate()).padStart(2, '0') + ' ' +
        String(date.getUTCHours()).padStart(2, '0') + ':' +
        String(date.getUTCMinutes()).padStart(2, '0') + ':' +
        String(date.getUTCSeconds()).padStart(2, '0');
}

/* Форматирование времени */
function fmt(n) {
    n = Math.max(0, Math.floor(Number(n) || 0));

    if (n === 0) return 'Отсутствует';

    const hours = Math.floor(n / 3600);
    const minutes = Math.floor((n % 3600) / 60);
    const seconds = n % 60;

    const parts = [];

    if (hours > 0) parts.push(hours + ' ч.');
    if (minutes > 0) parts.push(minutes + ' мин.');
    if (seconds > 0) parts.push(seconds + ' сек.');

    return parts.join(' ');
}

function highlightText(element, query) {
    if (!query) return;

    var walker = document.createTreeWalker(
        element,
        NodeFilter.SHOW_TEXT
    );

    var nodes = [];
    while (walker.nextNode()) {
        nodes.push(walker.currentNode);
    }

    nodes.forEach(function(node) {
        var text = node.nodeValue;
        var lower = text.toLowerCase();
        var search = query.toLowerCase();
        var index = lower.indexOf(search);

        if (index === -1) return;

        var fragment = document.createDocumentFragment();
        var start = 0;

        while (index !== -1) {
            fragment.appendChild(
                document.createTextNode(text.substring(start, index))
            );

            var mark = document.createElement('span');
            mark.className = 'history-match';
            mark.textContent = text.substring(index, index + search.length);
            fragment.appendChild(mark);

            start = index + search.length;
            index = lower.indexOf(search, start);
        }

        fragment.appendChild(
            document.createTextNode(text.substring(start))
        );

        node.parentNode.replaceChild(fragment, node);
    });
}

/* Раскрытие и сворачивание найденных страниц */
var activeFoundButton = null;
var activeFoundPages = null;
var activeFoundPlaceholder = null;

function closeFoundPages() {
    if (!activeFoundPages) return;

    activeFoundPages.hidden = true;

    if (activeFoundPlaceholder) {
        activeFoundPlaceholder.replaceWith(activeFoundPages);
    }

    activeFoundButton.setAttribute('aria-expanded', 'false');

    activeFoundButton = null;
    activeFoundPages = null;
    activeFoundPlaceholder = null;
}

document.addEventListener('click', function(e) {
    var btn = e.target.closest('.history-found-toggle');

    if (btn) {
        if (activeFoundButton === btn) {
            closeFoundPages();
            return;
        }

        closeFoundPages();

        var pages = btn.nextElementSibling;

        if (!pages || !pages.classList.contains('history-found-pages')) return;

        activeFoundButton = btn;
        activeFoundPages = pages;

        activeFoundPlaceholder = document.createComment('history-found-pages');
        pages.parentNode.insertBefore(activeFoundPlaceholder, pages);

        document.body.appendChild(pages);

        pages.hidden = false;
btn.setAttribute('aria-expanded', 'true');



        var rect = btn.getBoundingClientRect();
        var width = pages.offsetWidth;
        var height = pages.offsetHeight;

        pages.style.left = Math.max(8, Math.min(rect.right - width, window.innerWidth - width - 8)) + 'px';

        var top = rect.bottom + 7;

        if (top + height > window.innerHeight - 8) {
            top = rect.top - height - 7;
        }

        pages.style.top = Math.max(8, top) + 'px';

        return;
    }

    if (activeFoundPages && (
        activeFoundPages.contains(e.target) ||
        !e.target.closest('.history-found-pages')
    )) {
        closeFoundPages();
    }
});

function scrollToVisitor(element) {
    var row = element.previousElementSibling;
    if (!row || row.tagName !== 'TR') return;

    var top = row.getBoundingClientRect().top + window.scrollY;

    window.scrollTo({
        top: Math.max(0, top),
        behavior: 'smooth'
    });
}
</script>


<style>
/* =====================================================
   DREADMOOR — ANGLER'S MONITOR
   Dark fishing-survival / industrial maritime interface
===================================================== */

:root {
    --bg: #10191b;
    --bg-deep: #0a1113;
    --surface: #192528;
    --surface-light: #202f32;
    --surface-raised: #263638;

    --text: #d3d6c9;
    --text-bright: #edf0df;
    --muted: #899794;

    --accent: #80a99d;
    --accent-bright: #a4c7b6;
    --accent-dark: #456d63;

    --green: #83aa83;
    --green-light: #263e34;

    --gold: #c4a36a;
    --gold-dark: #806541;

    --rust: #b87550;
    --danger: #bd6556;

    --border: #354648;
    --border-light: #465a5b;

    --radius: 5px;

    --shadow:
        0 8px 24px rgba(0,0,0,.32),
        inset 0 1px 0 rgba(255,255,255,.025);

    --shadow-deep:
        0 12px 30px rgba(0,0,0,.45),
        inset 0 1px 0 rgba(255,255,255,.025);

    --inset:
        inset 0 2px 6px rgba(0,0,0,.35);

    --metal:
        linear-gradient(145deg, #263638, #192426);
}

/* =====================================================
   GLOBAL
===================================================== */

* {
    box-sizing: border-box;
}

html {
    color-scheme: dark;
    scrollbar-color: #536a67 #111b1d;
    scrollbar-width: thin;
}

body {
    margin: 0;
    background:
        radial-gradient(ellipse at 50% -15%, rgba(65,105,98,.16), transparent 55%),
        linear-gradient(180deg, #142023 0%, #10191b 55%, #0c1416 100%);
    color: var(--text);
    font-family:
        "Segoe UI",
        Roboto,
        Arial,
        sans-serif;
    font-size: 14px;
    line-height: 1.5;
}

body::before {
    content: "";
    position: fixed;
    inset: 0;
    z-index: -1;
    pointer-events: none;
    opacity: .14;
    background-image:
        repeating-linear-gradient(
            0deg,
            transparent,
            transparent 3px,
            rgba(185,210,190,.025) 4px
        );
}

button,
input {
    font: inherit;
}

a {
    color: var(--accent);
    text-decoration: none;
    transition: color .2s ease, border-color .2s ease;
}

a:hover {
    color: var(--accent-bright);
}

/* =====================================================
   TOPBAR — SHIP CONTROL PANEL
===================================================== */

.topbar {
    position: relative;
    display: flex;
    align-items: center;
    justify-content: space-between;
    min-height: 70px;
    padding: 0 32px;

    background:
        linear-gradient(180deg, rgba(42,59,59,.98), rgba(22,35,37,.99));

    border-bottom: 2px solid #53675e;

    color: var(--text-bright);

    box-shadow:
        0 5px 20px rgba(0,0,0,.4),
        inset 0 1px 0 rgba(255,255,255,.07);
}

.topbar::after {
    content: "";
    position: absolute;
    bottom: -3px;
    left: 32px;
    right: 32px;
    height: 1px;
    background: rgba(192,163,106,.35);
}

.topbar strong {
    display: flex;
    align-items: center;
    gap: 12px;

    color: #d8d8c8;
    font-size: 17px;
    font-weight: 800;
    letter-spacing: 2px;
    text-transform: uppercase;
}



.topbar nav a {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 38px;
    padding: 0 17px;

    border: 1px solid #53625c;
    border-radius: 3px;

    background:
        linear-gradient(180deg, #354747, #243436);

    color: #c4cec1;

    font-size: 11px;
    font-weight: 800;
    letter-spacing: 1.3px;
    text-transform: uppercase;

    box-shadow:
        0 3px 8px rgba(0,0,0,.25),
        inset 0 1px 0 rgba(255,255,255,.06);

    transition: .2s ease;
}

.topbar nav a:hover {
    border-color: var(--gold-dark);
    background: linear-gradient(180deg, #465b56, #293d3b);
    color: #e7d4a9;
    transform: translateY(-1px);
}

/* =====================================================
   MAIN AREA
===================================================== */

.wrap {
    width: calc(100% - 44px);
    max-width: 1650px;
    margin: 30px auto;
}

/* =====================================================
   SEARCH — NAVIGATION CONSOLE
===================================================== */

.search {
    display: flex;
    align-items: center;
    gap: 12px;

    padding: 16px;
    margin-bottom: 17px;

    border: 1px solid var(--border);
    border-top: 2px solid #52675f;
    border-radius: var(--radius);

    background:
        linear-gradient(145deg, #1d2b2e, #162225);

    box-shadow: var(--shadow);
}

.search input {
    flex: 1;
    min-width: 180px;
    height: 43px;

    padding: 0 15px;

    border: 1px solid #3c5151;
    border-radius: 3px;
    outline: none;

    background: #101a1c;
    color: var(--text-bright);

    box-shadow: var(--inset);

    transition: .2s ease;
}

.search input:focus {
    border-color: var(--accent-dark);
    background: #142224;
    box-shadow:
        var(--inset),
        0 0 0 2px rgba(128,169,157,.12);
}

.search input::placeholder {
    color: #71817e;
}

.search button,
.search a {
    display: inline-flex;
    align-items: center;
    justify-content: center;

    min-height: 43px;
    padding: 0 20px;

    border: 1px solid;
    border-radius: 3px;

    font-size: 11px;
    font-weight: 800;
    letter-spacing: 1px;
    text-transform: uppercase;

    cursor: pointer;
    transition: .2s ease;
}

.search button {
    border-color: #647f70;

    background:
        linear-gradient(180deg, #617f6c, #3c5b4c);

    color: #f0eee0;

    box-shadow:
        0 3px 8px rgba(0,0,0,.25),
        inset 0 1px 0 rgba(255,255,255,.12);
}

.search button:hover {
    border-color: #9ab69b;
    filter: brightness(1.13);
    transform: translateY(-1px);
}

.search button:active {
    transform: translateY(1px);
}

.search a {
    border-color: #465857;
    background: linear-gradient(180deg, #344747, #243638);
    color: #b9c9bd;
}

.search a:hover {
    border-color: var(--gold-dark);
    color: #e1c48c;
    background: #354747;
}

/* =====================================================
   META — EXPEDITION STATUS
===================================================== */

.meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 9px;

    padding: 15px 19px;
    margin-bottom: 19px;

    border: 1px solid var(--border);
    border-left: 3px solid var(--gold-dark);
    border-radius: var(--radius);

    background:
        linear-gradient(120deg, #1e2d2f, #172426);

    color: var(--muted);
    font-size: 12px;

    box-shadow: var(--shadow);
}

.meta a {
    display: inline-flex;
    align-items: center;
    gap: 5px;

    padding: 6px 11px;

    border: 1px solid #405451;
    border-radius: 3px;

    background: #243638;
    color: #a9c2b5;

    font-size: 11px;
    font-weight: 750;
    letter-spacing: .3px;

    transition: .2s ease;
}

.meta a:hover {
    border-color: var(--accent-dark);
    background: #304744;
    color: #d5e5d7;
}

.meta strong {
    color: var(--gold);
}

/* New visitor counters */

.meta a .new-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;

    min-width: 22px;
    height: 20px;
    padding: 0 6px;
    margin-left: 5px;

    border: 1px solid #647c62;
    border-radius: 3px;

    background: #304b3b;
    color: #c1e0b7;

    font-size: 11px;
    font-weight: 800;
    line-height: 1;
}

/* =====================================================
   TABLE — SHIP'S LOGBOOK
===================================================== */

.table-wrap {
    overflow-x: auto;

    padding: 7px;

    border: 1px solid #405251;
    border-top: 2px solid #65786c;
    border-radius: 5px;

    background:
        linear-gradient(145deg, #1c292b, #142023);

    box-shadow: var(--shadow-deep);
}

table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
}

table:not(.inner) {
    min-width: 1100px;
}

table:not(.inner) th:last-child,
table:not(.inner) td:last-child {
    width: 275px;
    min-width: 275px;
}

table thead th {
    padding: 15px 13px;

    border-bottom: 1px solid #435654;

    background:
        linear-gradient(180deg, #2c3d3d, #223233);

    color: #b4c1b4;

    font-size: 10px;
    font-weight: 800;
    letter-spacing: 1.2px;
    text-align: left;
    text-transform: uppercase;
    white-space: nowrap;
}

table tbody td {
    padding: 14px 13px;

    border-bottom: 1px solid rgba(75,99,94,.35);

    color: #c2c9bd;
    vertical-align: middle;
}

table tbody tr:not(.history-row) {
    transition: background .2s ease;
}

table tbody tr:not(.history-row):hover {
    background: rgba(118,157,139,.07);
}

table tbody tr:last-child td {
    border-bottom: 0;
}

table td small {
    display: block;
    margin-top: 5px;

    color: #84928c;
    font-size: 11px;
    line-height: 1.5;
}

table td.url {
    max-width: 390px;
    overflow-wrap: anywhere;
}

table td.url > a {
    color: #a8c6b5;
    font-weight: 650;
}

table td.url > a:hover {
    color: #d1e4ce;
}

table td.url small {
    overflow-wrap: anywhere;
    color: #7e928a;
}

.empty {
    padding: 40px !important;
    color: #87958d;
    text-align: center;
}

/* =====================================================
   VISITOR IDENTITY
===================================================== */

.identity-edit {
    display: block;
    max-width: 230px;

    padding: 0;
    border: 0;

    background: transparent;
    color: #d0d5c7;

    font: inherit;
    font-weight: 750;
    text-align: left;

    cursor: pointer;
    transition: color .2s ease;
}

.identity-edit:hover {
    color: var(--gold);
}

.identity-edit small {
    display: block;
    margin-top: 5px;

    color: #87958e;
    font-size: 11px;
    font-weight: 400;
}

/* =====================================================
   HISTORY BUTTONS
===================================================== */

.history-actions {
    display: flex;
    flex-direction: row;
    flex-wrap: nowrap;
    align-items: stretch;
    gap: 8px;

    width: 100%;
    min-width: 255px;

    justify-content: flex-end;
    padding-right: 10px;
}

.history-actions > .history-main-btn {
    flex: 0 0 100px;
    width: 100px;
}

.history-actions > .history-found {
    flex: 1 1 auto;
    min-width: 0;
}

.history-main-btn,
.history-found-toggle {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 6px;

    width: 100%;
    min-height: 44px;
    padding: 8px 7px;

    border: 1px solid #536965;
    border-radius: 3px;

    font-family: inherit;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: .4px;
    line-height: 1.2;
    white-space: nowrap;

    cursor: pointer;
    transition: .2s ease;
}

.history-main-btn {
    background:
        linear-gradient(180deg, #3a5050, #26393a);

    color: #c0d0c3;

    box-shadow:
        0 3px 7px rgba(0,0,0,.25),
        inset 0 1px 0 rgba(255,255,255,.05);
}

.history-found {
    position: relative;
    min-width: 0;
}

.history-found-toggle {
    border-color: #526e5d;

    background:
        linear-gradient(180deg, #354d40, #263b32);

    color: #bad1b8;

    box-shadow:
        0 3px 7px rgba(0,0,0,.25),
        inset 0 1px 0 rgba(255,255,255,.05);
}

.history-found-toggle span {
    white-space: nowrap;
}

.history-found-toggle strong {
    display: inline-flex;
    align-items: center;
    justify-content: center;

    min-width: 19px;
    height: 19px;
    padding: 0 5px;

    border: 1px solid #6b8869;
    border-radius: 3px;

    background: #405c43;
    color: #d0e4bd;

    font-size: 11px;
    flex-shrink: 0;
}

.history-main-btn::after,
.history-found-toggle::after {
    content: "+";

    display: inline-flex;
    align-items: center;
    justify-content: center;

    width: 19px;
    height: 19px;
    flex: 0 0 19px;

    border: 1px solid rgba(190,205,185,.2);
    border-radius: 3px;

    font-size: 15px;
    font-weight: 600;
    line-height: 1;
}

.history-main-btn::after {
    background: #263b3b;
    color: var(--accent-bright);
}

.history-found-toggle::after {
    background: #304b3b;
    color: #b6d5aa;
}

.history-main-btn:hover,
.history-found-toggle:hover {
    transform: translateY(-1px);
    filter: brightness(1.18);
    border-color: var(--gold-dark);
}

.history-main-btn:active,
.history-found-toggle:active {
    transform: translateY(1px);
}

.history-main-btn[aria-expanded="true"],
.history-found-toggle[aria-expanded="true"] {
    border-color: var(--gold-dark);
    filter: brightness(1.2);
}

.history-main-btn[aria-expanded="true"]::after,
.history-found-toggle[aria-expanded="true"]::after {
    content: "−";
}

/* =====================================================
   FOUND PAGES
===================================================== */

.matched-history-page {
    width: 100%;
    min-width: 0;
    min-height: 34px;

    padding: 6px 5px;

    border: 1px solid #536f5d;
    border-radius: 3px;

    background: linear-gradient(180deg, #354e40, #273c33);
    color: #c3d9b8;

    font-size: 12px;
    font-weight: 750;
    text-align: center;
    white-space: nowrap;

    cursor: pointer;
    transition: .2s ease;
}

.matched-history-page:hover {
    transform: translateY(-1px);
    border-color: #9aae7e;
    background: #415b43;
    color: #e3edce;
}

.matched-history-page:active {
    transform: translateY(1px);
}

/* =====================================================
   FOUND RESULTS
===================================================== */

.history-matches {
    padding: 13px;

    border: 1px solid #536f5d;
    border-left: 3px solid #8da77b;
    border-radius: 4px;

    background:
        linear-gradient(145deg, #253b32, #1b2c29);

    box-shadow: var(--shadow);
}

.history-matches-title {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;

    margin-bottom: 11px;

    color: #c0d6b7;
    font-size: 12px;
    font-weight: 800;
    letter-spacing: .5px;
}

.history-matches-title span {
    padding: 3px 9px;

    border: 1px solid #607c60;
    border-radius: 3px;

    background: #344b39;
    color: #c7deb6;

    font-size: 11px;
}

.history-pages {
    display: flex;
    flex-wrap: wrap;
    gap: 7px;
}

.history-matches-hint {
    margin-top: 9px;
    color: #81968a;
    font-size: 10px;
}

/* =====================================================
   EXPANDED HISTORY
===================================================== */

.history-row > td {
    padding: 18px !important;

    background: #142124;

    border-bottom: 1px solid #3a4f4e !important;
}

.history-content {
    padding: 17px;

    overflow-x: auto;

    border: 1px solid #405553;
    border-top: 2px solid #687c6e;
    border-radius: 4px;

    background:
        linear-gradient(145deg, #1d2c2e, #152224);

    color: #a9b8ae;

    box-shadow: var(--inset);
}

.history-content > table {
    min-width: 750px;
}

.inner {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
}

.inner thead th {
    padding: 11px;

    border-bottom: 1px solid #435654;

    background: #263839;
    color: #aebdb1;

    font-size: 10px;
    letter-spacing: .8px;
}

.inner tbody td {
    padding: 12px;

    border-bottom: 1px solid rgba(75,99,94,.35);

    color: #c0c9bd;
    font-size: 12px;
}

.inner tbody tr:last-child td {
    border-bottom: 0;
}

.inner tbody tr:hover {
    background: rgba(128,169,157,.06);
}

.inner td.url {
    max-width: 300px;
    overflow-wrap: anywhere;
}

.inner td.url a {
    color: #a8c6b5;
    font-weight: 600;
}

/* =====================================================
   SEARCH HIGHLIGHT
===================================================== */

.history-row.search-match {
    background: #293d32 !important;
    outline: 2px solid #819e70;
    outline-offset: -2px;
    transition: background .2s ease;
}

.history-row.search-match td {
    background: transparent !important;
}

.history-match {
    padding: 1px 3px;

    border: 1px solid rgba(196,163,106,.45);
    border-radius: 2px;

    background: rgba(153,112,54,.28);
    color: #f0d39a;

    font-weight: 700;

    box-decoration-break: clone;
    -webkit-box-decoration-break: clone;
}

/* =====================================================
   HISTORY PAGINATION
===================================================== */

.history-pagination {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-wrap: wrap;
    gap: 13px;

    padding: 17px 0 3px;
}

.history-pagination button {
    min-height: 34px;
    padding: 6px 14px;

    border: 1px solid #4b625d;
    border-radius: 3px;

    background: linear-gradient(180deg, #344848, #243638);
    color: #b8cbbd;

    font-size: 11px;
    font-weight: 750;
    letter-spacing: .5px;

    cursor: pointer;
    transition: .2s ease;
}

.history-pagination button:hover:not(:disabled) {
    border-color: var(--gold-dark);
    color: #e5d0a2;
    transform: translateY(-1px);
}

.history-pagination button:active:not(:disabled) {
    transform: translateY(1px);
}

.history-pagination button:disabled {
    opacity: .35;
    cursor: default;
}

.history-pagination span {
    color: #9aa79d;
    font-size: 12px;
}

/* =====================================================
   MAIN PAGINATION
===================================================== */

.main-pagination {
    display: flex;
    align-items: center;
    justify-content: center;
    flex-wrap: wrap;
    gap: 9px;

    padding: 23px 0 32px;
}

.main-pagination a,
.main-pagination span {
    display: inline-flex;
    align-items: center;
    justify-content: center;

    min-width: 39px;
    min-height: 39px;
    padding: 7px 12px;

    border: 1px solid #405452;
    border-radius: 3px;

    background: linear-gradient(180deg, #2b3d3e, #1d2e30);
    color: #aebdb1;

    font-size: 12px;
    font-weight: 750;

    text-decoration: none;
    transition: .2s ease;
}

.main-pagination a:hover {
    transform: translateY(-1px);
    border-color: var(--gold-dark);
    color: #e3c991;
}

.main-pagination .current {
    border-color: #81977b;

    background: linear-gradient(180deg, #657e68, #405a49);
    color: #f0efdc;

    box-shadow:
        0 3px 9px rgba(0,0,0,.3),
        inset 0 1px 0 rgba(255,255,255,.1);
}

/* =====================================================
   LOGIN — CAPTAIN'S ACCESS
===================================================== */

.login-page {
    display: flex;
    align-items: center;
    justify-content: center;

    min-height: 100vh;
    padding: 20px;

    background:
        radial-gradient(ellipse at 50% 35%, rgba(68,107,99,.17), transparent 55%),
        linear-gradient(180deg, #142124, #0a1214);
}

.login-box {
    position: relative;

    width: 100%;
    max-width: 390px;
    padding: 35px;

    border: 1px solid #52645d;
    border-top: 3px solid #8a9b79;
    border-radius: 4px;

    background:
        linear-gradient(145deg, #263638, #182628);

    box-shadow:
        0 18px 50px rgba(0,0,0,.55),
        inset 0 1px 0 rgba(255,255,255,.06);
}

.login-box::before {
    content: "⚓  DREADMOOR / ACCESS TERMINAL";

    display: block;
    margin-bottom: 22px;

    color: var(--gold);
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 2px;
    text-align: center;
}

.login-box h1 {
    margin: 0 0 28px;

    color: #e0dfcf;

    font-size: 22px;
    font-weight: 800;
    letter-spacing: 1.5px;
    text-align: center;
    text-transform: uppercase;
}

.login-box label {
    display: block;
    margin-bottom: 18px;

    color: #aab8ad;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: .5px;
}

.login-box input {
    display: block;

    width: 100%;
    height: 45px;

    margin-top: 8px;
    padding: 0 13px;

    border: 1px solid #435958;
    border-radius: 3px;
    outline: none;

    background: #111d1f;
    color: #e2e5d8;

    box-shadow: var(--inset);
    transition: .2s ease;
}

.login-box input:focus {
    border-color: var(--accent);
    box-shadow:
        var(--inset),
        0 0 0 2px rgba(128,169,157,.12);
}

.login-box button {
    width: 100%;
    height: 45px;

    margin-top: 7px;

    border: 1px solid #718a72;
    border-radius: 3px;

    background: linear-gradient(180deg, #617d67, #3c5949);
    color: #f0efdc;

    font-size: 11px;
    font-weight: 800;
    letter-spacing: 1.5px;
    text-transform: uppercase;

    cursor: pointer;

    box-shadow:
        0 4px 10px rgba(0,0,0,.3),
        inset 0 1px 0 rgba(255,255,255,.1);

    transition: .2s ease;
}

.login-box button:hover {
    filter: brightness(1.15);
    border-color: #a0b58d;
    transform: translateY(-1px);
}

.login-box button:active {
    transform: translateY(1px);
}

.error {
    padding: 11px 13px;

    border: 1px solid #86564b;
    border-left: 3px solid var(--danger);
    border-radius: 3px;

    background: #392725;
    color: #e0a294;

    font-size: 13px;
}

/* =====================================================
   ANIMATION
===================================================== */

@media (prefers-reduced-motion: no-preference) {
    .history-content,
    .history-matches {
        animation: logbook-open .28s ease-out;
    }

    .history-main-btn,
    .history-main-btn::after,
    .history-found-toggle,
    .history-found-toggle::after {
        will-change: transform;
    }

    @keyframes logbook-open {
        0% {
            opacity: 0;
            transform: translateY(-5px);
        }

        100% {
            opacity: 1;
            transform: translateY(0);
        }
    }
}

/* =====================================================
   RESPONSIVE
===================================================== */

@media (max-width: 700px) {

    .topbar {
        min-height: 57px;
        padding: 0 15px;
    }

    .topbar strong {
        font-size: 13px;
        letter-spacing: 1px;
    }

    .topbar strong::before {
        font-size: 18px;
    }

    .topbar nav a {
        min-height: 34px;
        padding: 0 10px;
        font-size: 10px;
    }

    .wrap {
        width: calc(100% - 20px);
        margin: 16px auto;
    }

    .search {
        flex-wrap: wrap;
        padding: 12px;
        gap: 9px;
    }

    .search input {
        flex-basis: 100%;
        min-width: 0;
    }

    .search button,
    .search a {
        flex: 1;
        padding: 0 12px;
    }

    .meta {
        padding: 12px;
        gap: 7px;
        align-items: flex-start;
        flex-direction: column;
    }

    .meta a {
        max-width: 100%;
    }

    .table-wrap {
        overflow: visible;
        padding: 8px;
        border-radius: 4px;
    }

    table:not(.inner) {
        min-width: 0;
        width: 100%;
    }

    table:not(.inner) thead {
        display: none;
    }

    table:not(.inner) tbody {
        display: block;
        width: 100%;
    }

    /* Visitor cards */

    table:not(.inner) tbody > tr:not(.history-row) {
        display: flex;
        flex-direction: column;

        width: 100%;

        margin-bottom: 12px;
        padding: 10px;

        border: 1px solid #405452;
        border-top: 2px solid #63786b;
        border-radius: 4px;

        background:
            linear-gradient(145deg, #263638, #1b292b);

        box-shadow: 0 5px 13px rgba(0,0,0,.25);
    }

    table:not(.inner) tbody > tr:not(.history-row) > td {
        display: block;

        width: 100%;
        min-width: 0;

        padding: 9px 5px;

        border-bottom: 1px solid rgba(86,111,101,.35);

        overflow-wrap: anywhere;
    }

    table:not(.inner) tbody > tr:not(.history-row) > td:last-child {
        width: 100%;
        min-width: 0;

        padding-top: 12px;
        border-bottom: 0;
    }

    /* Visitor */

    .identity-edit {
        max-width: 100%;
        width: 100%;
    }

    /* Last page */

    table:not(.inner) td.url {
        max-width: none;
    }

    /* History buttons */

    .history-actions {
        min-width: 0;
        width: 100%;

        padding-right: 0;
        justify-content: stretch;
    }

    .history-actions > .history-main-btn {
        flex: 1 1 50%;
        width: auto;
    }

    .history-actions > .history-found {
        flex: 1 1 50%;
    }

    /* Expanded history */

    table:not(.inner) tr.history-row {
        display: block;
        width: 100%;
        max-width: 100%;
    }

    table:not(.inner) tr.history-row[hidden] {
        display: none !important;
    }

    table:not(.inner) tr.history-row > td {
        display: block;

        width: 100%;
        max-width: 100%;

        box-sizing: border-box;
        padding: 8px !important;
    }

    .history-content {
        width: 100%;
        max-width: 100%;
        min-width: 0;

        padding: 10px;
        overflow: hidden;

        box-sizing: border-box;
    }

    .history-content > table.inner {
        display: block;

        width: 100%;
        min-width: 0;
        max-width: 100%;

        table-layout: fixed;

        background: transparent;
        border: 0;
    }

    .history-content > table.inner thead {
        display: none;
    }

    .history-content > table.inner tbody {
        display: block;
        width: 100%;
    }

    .history-content > table.inner tbody > tr {
        display: flex;
        flex-direction: column;

        width: 100%;
        max-width: 100%;

        box-sizing: border-box;

        margin-bottom: 10px;
        padding: 8px;

        border: 1px solid #405452;
        border-top: 2px solid #657b6d;
        border-radius: 4px;

        background: #202f31;
    }

    .history-content > table.inner tbody > tr > td {
        display: block;

        width: 100%;
        min-width: 0;
        max-width: 100%;

        box-sizing: border-box;

        padding: 7px 4px;

        overflow-wrap: anywhere;

        border-bottom: 1px solid rgba(86,111,101,.35);
    }

    .history-content > table.inner tbody > tr > td:last-child {
        border-bottom: 0;
    }


    .history-content > table.inner tbody > tr > td::before {
        display: block;

        margin-bottom: 4px;

        color: var(--gold);
        font-size: 10px;
        font-weight: 800;
        letter-spacing: .8px;
        text-transform: uppercase;
    }

    .history-content > table.inner td.url,
    .history-content > table.inner td a {
        overflow-wrap: anywhere;
        word-break: break-word;
    }

    .history-pagination {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        gap: 8px;

        width: 100%;
        box-sizing: border-box;
    }

    /* Visitor card labels */

    table:not(.inner) tbody > tr:not(.history-row) > td:nth-child(1)::before {
        content: "<?= !$showBots ? 'Последнее посещение' : 'Последнее присутствие' ?>";
    }

    table:not(.inner) tbody > tr:not(.history-row) > td:nth-child(2)::before {
        content: "<?= !$showBots ? 'Посетитель' : 'Страница' ?>";
    }

    table:not(.inner) tbody > tr:not(.history-row) > td:nth-child(3)::before {
        content: "<?= !$showBots ? 'Последняя страница' : 'Запросов' ?>";
    }

    <?php if (!$showBots): ?>

    table:not(.inner) tbody > tr:not(.history-row) > td:nth-child(4)::before {
        content: "Всего запросов";
    }
    table:not(.inner) tbody > tr:not(.history-row) > td:nth-child(5)::before {
        content: "Активности";
    }

    table:not(.inner) tbody > tr:not(.history-row) > td:nth-child(6)::before {
        content: "Ошибок";
    }
    <?php endif; ?>

    table:not(.inner) tbody > tr:not(.history-row) > td::before {
        display: block;

        margin-bottom: 4px;

        color: var(--gold);
        font-size: 10px;
        font-weight: 800;
        letter-spacing: .7px;
        text-transform: uppercase;
    }

    .main-pagination {
        gap: 7px;
    }

    .main-pagination a,
    .main-pagination span {
        min-width: 35px;
        min-height: 35px;
        padding: 5px 9px;
    }

    .login-box {
        padding: 26px 22px;
    }
}

/* =====================================================
   FOUND PAGES — FLOATING PANEL
===================================================== */

.history-found-pages {
    position: fixed;
    z-index: 9999;

    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(65px, 1fr));
    gap: 6px;

    width: 220px;
    max-width: 80vw;

    padding: 10px;

    border: 1px solid #617968;
    border-top: 2px solid #a2a77a;
    border-radius: 4px;

    background:
        linear-gradient(145deg, #263b35, #182a29);

    box-shadow:
        0 12px 30px rgba(0,0,0,.55),
        inset 0 1px 0 rgba(255,255,255,.05);
}

.history-found-pages[hidden] {
    display: none;
}

/* =====================================================
   ACTIVE NAVIGATION
===================================================== */

a.active {
    border-color: #718b73 !important;
    background: #344d3d !important;
    color: #d6e5c4 !important;
    font-weight: 800;
}

/* =====================================================
   IDENTITY COLORS
===================================================== */

.identity-name {
    align-items: flex-start;
    gap: 2px;

    color: #a8c99e;
    font-weight: 750;
}

.no-identity-name {
    align-items: flex-start;
    gap: 2px;

    color: #8b9992;
    font-weight: 750;
}

.identity-status {
    border-radius: 3px;
    border: 1px solid #526d66;

    background: #263e3a;
    color: #a8cbbd;

    white-space: nowrap;
    line-height: inherit;
}

.no-identity-status {
    border-radius: 3px;
    border: 1px solid #465452;

    background: #293536;
    color: #9aa6a0;

    white-space: nowrap;
    line-height: inherit;
}

/* =====================================================
   SCROLLBARS
===================================================== */

* {
    scrollbar-width: thin;
    scrollbar-color: #536a64 #172426;
}

*::-webkit-scrollbar {
    width: 9px;
    height: 9px;
}

*::-webkit-scrollbar-track {
    background: #142023;
}

*::-webkit-scrollbar-thumb {
    border: 2px solid #142023;
    border-radius: 2px;
    background: #536a64;
}

*::-webkit-scrollbar-thumb:hover {
    background: #829987;
}

/* =====================================================
   SELECTION
===================================================== */

::selection {
    background: #536f60;
    color: #f0f0df;
}


/* =====================================================
   RUNDOM
===================================================== */

body {
    background:
        linear-gradient(rgba(7, 12, 17, .72), rgba(7, 12, 17, .88)),
        url('./bg.png') center top / cover fixed;
    background-color: #080e14;
}


/* Подписи полей */


@media (max-width: 700px) {


    .history-content > table.inner tbody > tr > td:nth-child(1)::before {
        content: "Запрос";
    }

    .history-content > table.inner tbody > tr > td:nth-child(2)::before {
        content: "<?= !$showBots ? 'Страница' : 'Источник' ?>";
    }

    .history-content > table.inner tbody > tr > td:nth-child(3)::before {
        content: "<?= !$showBots ? 'Источник' : 'Бот' ?>";
    }

    .history-content > table.inner tbody > tr > td:nth-child(4)::before {
        content: "<?= !$showBots ? 'Активность' : 'Браузер' ?>";
    }

    <?php if (!$showBots): ?>

    .history-content > table.inner tbody > tr > td:nth-child(5)::before {
        content: "Присутствие";
    }
    .history-content > table.inner tbody > tr > td:nth-child(6)::before {
        content: "Ошибки";
    }

    <?php endif; ?>
}
</style>


</body>
</html>