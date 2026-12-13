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
<title>Мониторинг — вход</title>
<link rel="icon" type="image/png" href="/modules/iznanochka_mira.ico">
<link rel="stylesheet" href="style.css">
</head>
<body class="login-page">
<form class="login-box" method="post">
<h1>Мониторинг</h1>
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

$matchedPages = [];

if ($q !== '' && !ctype_digit($q) && $visitors) {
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
<title>Мониторинг посетителей</title>
<link rel="icon" type="image/png" href="/modules/iznanochka_mira.ico">
<link rel="stylesheet" href="style.css">
</head>
<body>

<header class="topbar">
<strong>Мониторинг посетителей</strong>
<nav><a href="?logout=1">Выйти</a></nav>
</header>

<main class="wrap">

<form class="search" method="get">
<input name="q" value="<?=h($q)?>" placeholder="ID профиля, email профиля, источник захода или адрес страницы">
<?php if ($showBots): ?><input type="hidden" name="bots" value="1"><?php endif; ?>
<?php if ($botMonthOnly): ?><input type="hidden" name="bot_month" value="1"><?php endif; ?>
<button>Найти</button>
<a href="index.php">Сбросить</a>
</form>

<div class="meta">
    <?= !$showBots ? 'Посетителей' : 'Ботов' ?> в выборке:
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
<th><?= !$showBots ? 'Браузер' : 'Бот' ?></th>
<th><?= !$showBots ? 'Последняя страница' : 'Запрос' ?></th>
<th><?= !$showBots ? 'Последняя активность' : 'Время запроса' ?></th>
<th>Подключений</th>
<th>Присутствия</th>
<th style="text-align: right;    padding-right: 25px;">Подробности</th>
</tr>
</thead>
<tbody>

<?php foreach ($visitors as $v): ?>
<?php
$hasIdentity = trim((string)$v['user_email']) !== '';
?>


<tr<?php 

$prevId = (!isset($_GET['bots']) and !isset($_GET['bot_month']))?  $previousVisitorId : ((isset($_GET['bots']) and isset($_GET['bot_month']))?$previousBotId:false);

	if($prevId and $v['id']>$prevId){
		
		echo ' style="background: #d1fae5;"';
		
	}

?>>


<td>
<button
    type="button"
    class="identity-edit"
    data-visitor-id="<?= (int)$v['id'] ?>"
    data-user-id="<?= (int)$v['user_id'] ?>"
    data-user-email="<?= h($v['user_email']) ?>"
    data-user-status="<?= h($v['user_status']) ?>"
    title="Нажмите, чтобы изменить данные посетителя"
>
    <?php if ($hasIdentity): ?>

        <?php if (trim((string)$v['user_email']) !== ''): ?>
            <span class="identity-name">
                <?= h($v['user_email']) ?>

                <?php if (trim((string)$v['user_status']) !== ''): ?>
                    <span class="identity-status">
                        (ID: <?= (int)$v['user_id'] ?> / <?= h($v['user_status']) ?>)
                    </span>
                <?php endif; ?>
            </span>

            <small>
                <?= h($v['device']) ?> · <?= h($v['os']) ?> · <?= h($v['browser']) ?>
            </small>
        <?php endif; ?>

    <?php else: ?>

        <span class="no-identity-name">
            Без авторизации №<?= sprintf('%03d', (int)$v['id']) ?>
        </span>

        <small>
            <?= h($v['device']) ?> · <?= h($v['os']) ?> · <?= h($v['browser']) ?>
        </small>

    <?php endif; ?>
</button>
</td>

<td class="url">
<a href="<?=h($v['last_url'])?>" target="_blank" rel="noopener"><?=h($v['last_title'] ?: $v['last_url'])?></a>
<small><?=h($v['last_url'])?></small>
</td>

<td><?=h(display_time($v['last_activity']))?></td>
<td><?= (int)$v['visits_count'] ?></td>
<td><?=h(duration((int)$v['total_seconds']))?></td>
<td>
    <?php if($v['visits_count']>0){ ?> <div class="history-actions">
    <button class="expand history-main-btn"
        type="button"
        data-id="<?= (int)$v['id'] ?>"
        aria-expanded="false">
        История
    </button>

    <?php if (!empty($matchedPages[(int)$v['id']])): ?>
    <div class="history-found">
        <button type="button" class="history-main-btn history-found-toggle"
            aria-expanded="false">
            <span>Найдено</span>
            <strong><?= (int)$matchedPages[(int)$v['id']]['count'] ?></strong>
        </button>

        <div class="history-found-pages" hidden>
            <?php foreach (array_keys($matchedPages[(int)$v['id']]['pages']) as $historyPage): ?>
                <button
                    type="button"
                    class="matched-history-page"
                    data-id="<?= (int)$v['id'] ?>"
                    data-page="<?= (int)$historyPage ?>"
                    data-query="<?= h($q) ?>"
                >Стр. <?= (int)$historyPage ?></button>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>
</div>
<? }else{ ?>

<? } ?>
</td>
</tr>

<tr class="history-row" id="history-<?= (int)$v['id'] ?>" hidden>
<td colspan="7"><div class="history-content">Загрузка…</div></td>
</tr>
<?php endforeach; ?>

<?php if (!$visitors): ?>
<tr><td colspan="7" class="empty">Ничего не найдено.</td></tr>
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

    fetch('visitor.php?id=' + encodeURIComponent(id) + '&page=' + page, {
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

        var html = '<table class="inner"><thead><tr>' +
            '<th>Источник захода</th>' +
            '<th>Страница</th>' +
            '<th>Начало</th>' +
            '<th>Присутствие</th>' +
            '<th>Последний сигнал</th>' +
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
                '<td class="url">' + source + '</td>' +
                '<td><a target="_blank" rel="noopener" href="' + esc(v.url) + '">' +
                esc(v.page_title || v.url) + '</a><small>' + esc(v.url) + '</small></td>' +
                '<td>' + esc(shiftDisplayTime(v.started_at)) + '</td>' +
                '<td>' + fmt(v.active_seconds) + '</td>' +
                '<td>' + esc(shiftDisplayTime(v.last_ping)) + '</td>' +
                '</tr>';
        }).join('');

        html += '</tbody></table>';

        html += '<div class="history-pagination">';

        if (data.total_pages > 1) {
            html += '<button type="button" data-page="' + (data.page - 1) + '"' +
                (data.page <= 1 ? ' disabled' : '') + '>← Назад</button>';
        }

        html += '<span>Страница ' + data.page + ' из ' + data.total_pages +
            ' · Всего: ' + data.total + '</span>';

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
    n = Number(n) || 0;

    if (n < 60) return n + ' сек.';

    return Math.floor(n / 60) + ' мин. ' + n % 60 + ' сек.';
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
   ОСНОВНЫЕ ПЕРЕМЕННЫЕ
===================================================== */
.meta a .new-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 22px;
    height: 20px;
    padding: 0 6px;
    margin-left: 5px;
    border-radius: 6px;
    background: #d1fae5;
    color: #047857;
    font-size: 11px;
    font-weight: 800;
    line-height: 1;
}
:root {
    --bg: #e8edf3;
    --surface: #edf2f7;
    --surface-light: #f7faff;
    --text: #26364a;
    --muted: #8290a2;
    --accent: #477db5;
    --accent-dark: #315d8b;
    --green: #398b65;
    --green-light: #e1f1e8;
    --radius: 15px;
    --shadow-out:
        7px 7px 16px rgba(139,153,171,.22),
        -7px -7px 16px rgba(255,255,255,.9);
    --shadow-in:
        inset 4px 4px 8px rgba(139,153,171,.18),
        inset -4px -4px 8px rgba(255,255,255,.9);
    --shadow-hover:
        9px 9px 19px rgba(139,153,171,.24),
        -9px -9px 19px rgba(255,255,255,.95);
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: var(--bg);
    color: var(--text);
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
    font-size: 14px;
    line-height: 1.5;
}

button,
input {
    font: inherit;
}

a {
    color: var(--accent-dark);
    text-decoration: none;
    transition: color .2s ease;
}

a:hover {
    color: #214e7d;
}

/* =====================================================
   ВЕРХНЯЯ ПАНЕЛЬ
===================================================== */

.topbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    min-height: 68px;
    padding: 0 32px;
    background: linear-gradient(145deg, #344d68, #26394f);
    color: #fff;
    box-shadow: 0 5px 16px rgba(35,52,72,.25), inset 0 1px 0 rgba(255,255,255,.12);
}

.topbar strong {
    font-size: 18px;
    font-weight: 700;
    letter-spacing: .3px;
}

.topbar nav a {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 37px;
    padding: 0 16px;
    border: 1px solid rgba(255,255,255,.15);
    border-radius: 10px;
    background: rgba(255,255,255,.09);
    color: #fff;
    box-shadow: 3px 3px 7px rgba(0,0,0,.14), inset 1px 1px 2px rgba(255,255,255,.12);
    transition: transform .2s, background .2s;
}

.topbar nav a:hover {
    background: rgba(255,255,255,.17);
    transform: translateY(-2px);
    text-decoration: none;
}

/* =====================================================
   ОСНОВНАЯ ОБЛАСТЬ
===================================================== */

.wrap {
    width: calc(100% - 44px);
    max-width: 1650px;
    margin: 30px auto;
}

/* =====================================================
   ПОИСК
===================================================== */

.search {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 17px;
    margin-bottom: 17px;
    border: 1px solid rgba(255,255,255,.8);
    border-radius: var(--radius);
    background: var(--surface);
    box-shadow: var(--shadow-out);
}

.search input {
    flex: 1;
    min-width: 180px;
    height: 43px;
    padding: 0 15px;
    border: 0;
    border-radius: 11px;
    outline: none;
    background: var(--surface);
    color: var(--text);
    box-shadow: var(--shadow-in);
    transition: box-shadow .25s, background .25s;
}

.search input:focus {
    background: #f5f9ff;
    box-shadow: var(--shadow-in), 0 0 0 2px rgba(71,125,181,.25);
}

.search input::placeholder {
    color: #a0adbc;
}

.search button,
.search a {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 43px;
    padding: 0 20px;
    border: 0;
    border-radius: 11px;
    font-weight: 650;
    cursor: pointer;
    transition: transform .2s, box-shadow .2s, filter .2s;
}

.search button {
    background: linear-gradient(145deg, #6096c9, #376d9f);
    color: #fff;
    box-shadow: 4px 4px 9px rgba(53,91,130,.25), inset 1px 1px 2px rgba(255,255,255,.3);
}

.search button:hover {
    filter: brightness(1.07);
    transform: translateY(-2px);
}

.search button:active {
    transform: translateY(1px) scale(.98);
    box-shadow: var(--shadow-in);
}

.search a {
    background: var(--surface);
    color: #65768a;
    box-shadow: var(--shadow-out);
}

.search a:hover {
    transform: translateY(-2px);
    text-decoration: none;
}

.search a:active {
    transform: translateY(1px);
    box-shadow: var(--shadow-in);
}

/* =====================================================
   ИНФОРМАЦИЯ
===================================================== */

.meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 9px;
    padding: 15px 19px;
    margin-bottom: 19px;
    border: 1px solid rgba(255,255,255,.8);
    border-radius: 13px;
    background: var(--surface);
    color: #78889a;
    font-size: 13px;
    box-shadow: var(--shadow-out);
}

.meta a {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 5px 10px;
    border-radius: 8px;
    background: #e9eff6;
    color: #416d98;
    box-shadow: 2px 2px 5px rgba(139,153,171,.16), -2px -2px 5px rgba(255,255,255,.8);
}

.meta a:hover {
    background: #e0eaf5;
    text-decoration: none;
}

.meta strong {
    color: #2f5e89;
}

/* =====================================================
   ТАБЛИЦА
===================================================== */
.table-wrap {
    overflow-x: auto;
    padding: 7px;
    border: 1px solid rgba(255,255,255,.85);
    border-radius: 17px;
    background: var(--surface);
    box-shadow: var(--shadow-out);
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
    border-bottom: 1px solid #dce4ed;
    color: #718198;
    background: transparent;
    font-size: 11px;
    font-weight: 750;
    letter-spacing: .6px;
    text-align: left;
    text-transform: uppercase;
    white-space: nowrap;
}

table tbody td {
    padding: 14px 13px;
    border-bottom: 1px solid rgba(203,215,228,.55);
    vertical-align: middle;
}

table tbody tr:not(.history-row) {
    transition: background .2s;
}

table tbody tr:not(.history-row):hover {
    background: rgba(255,255,255,.48);
}

table tbody tr:last-child td {
    border-bottom: 0;
}

table td small {
    display: block;
    margin-top: 5px;
    color: var(--muted);
    font-size: 11px;
    line-height: 1.5;
}

table td.url {
    max-width: 390px;
    overflow-wrap: anywhere;
}

table td.url > a {
    font-weight: 650;
}

table td.url small {
    overflow-wrap: anywhere;
}

.empty {
    padding: 40px !important;
    color: var(--muted);
    text-align: center;
}

/* =====================================================
   ПОСЕТИТЕЛЬ
===================================================== */

.identity-edit {
    display: block;
    max-width: 230px;
    padding: 0;
    border: 0;
    background: transparent;
    color: var(--text);
    font: inherit;
    font-weight: 700;
    text-align: left;
    cursor: pointer;
    transition: color .2s;
}

.identity-edit:hover {
    color: var(--accent);
}

.identity-edit small {
    display: block;
    margin-top: 5px;
    color: var(--muted);
    font-size: 11px;
    font-weight: 400;
}

/* =====================================================
   КНОПКИ ИСТОРИИ И ПОИСКА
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
    border: 1px solid rgba(255,255,255,.9);
    border-radius: 12px;
    font-family: inherit;
    font-size: 12px;
    font-weight: 750;
    line-height: 1.2;
    white-space: nowrap;
    cursor: pointer;
    transition: transform .25s, box-shadow .2s, background .2s;
}

.history-main-btn {
    background: linear-gradient(145deg, #f8fbff, #e1eaf3);
    color: #416e9b;
    box-shadow: 5px 5px 10px rgba(139,153,171,.22), -5px -5px 10px rgba(255,255,255,.9);
}

.history-found {
    position: relative;
    min-width: 0;
}

.history-found-toggle {
    background: linear-gradient(145deg, #f1faf4, #dcefe3);
    color: #347b59;
    box-shadow: 5px 5px 10px rgba(107,148,121,.15), -5px -5px 10px rgba(255,255,255,.9);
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
    border-radius: 6px;
    background: #cce8d6;
    color: #286c49;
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
    border-radius: 50%;
    font-size: 15px;
    font-weight: 600;
    line-height: 1;
}

.history-main-btn::after {
    background: linear-gradient(145deg, #fff, #dce7f2);
    color: #477db5;
}

.history-found-toggle::after {
    background: linear-gradient(145deg, #fff, #dcefe3);
    color: #347b59;
}

.history-main-btn:hover,
.history-found-toggle:hover {
    transform: translateY(-2px);
    box-shadow: var(--shadow-hover);
}

.history-main-btn:active,
.history-found-toggle:active {
    transform: scale(.97);
    box-shadow: var(--shadow-in);
}

.history-main-btn[aria-expanded="true"],
.history-found-toggle[aria-expanded="true"] {
    box-shadow: var(--shadow-in);
}

.history-main-btn[aria-expanded="true"]::after,
.history-found-toggle[aria-expanded="true"]::after {
    content: "−";
}

/* =====================================================
   СПИСОК НАЙДЕННЫХ СТРАНИЦ
===================================================== */



.matched-history-page {
    width: 100%;
    min-width: 0;
    min-height: 34px;
    padding: 6px 5px;
    border: 1px solid #d5e5da;
    border-radius: 7px;
    background: linear-gradient(145deg, #fff, #e8f4ec);
    color: #347b59;
    font-size: 12px;
    font-weight: 700;
    text-align: center;
    white-space: nowrap;
    cursor: pointer;
    transition: transform .2s, background .2s;
}

.matched-history-page:hover {
    transform: translateY(-2px);
    background: #dcefe3;
    border-color: #9ac9aa;
}

.matched-history-page:active {
    transform: translateY(1px);
    box-shadow: var(--shadow-in);
}

/* =====================================================
   РЕЗУЛЬТАТЫ ПОИСКА
===================================================== */

.history-matches {
    padding: 13px;
    border: 1px solid #d3e8dc;
    border-radius: 12px;
    background: linear-gradient(145deg, #edf8f1, #dfeee5);
    box-shadow: 4px 4px 9px rgba(116,155,130,.14), -4px -4px 9px rgba(255,255,255,.85);
}

.history-matches-title {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    margin-bottom: 11px;
    color: #347b59;
    font-size: 12px;
    font-weight: 750;
}

.history-matches-title span {
    padding: 3px 9px;
    border-radius: 20px;
    background: #d3eadc;
    color: #347b59;
    font-size: 11px;
    box-shadow: var(--shadow-in);
}

.history-pages {
    display: flex;
    flex-wrap: wrap;
    gap: 7px;
}

.history-matches-hint {
    margin-top: 9px;
    color: #82998a;
    font-size: 10px;
}

/* =====================================================
   РАСКРЫТАЯ ИСТОРИЯ
===================================================== */

.history-row > td {
    padding: 18px !important;
    background: #e8eef5;
    border-bottom: 1px solid #d5dfe9 !important;
}

.history-content {
    padding: 17px;
    overflow-x: auto;
    border: 1px solid rgba(255,255,255,.9);
    border-radius: 13px;
    background: var(--surface);
    color: #718198;
    box-shadow: var(--shadow-in);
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
    border-bottom: 1px solid #dce4ed;
    color: #718198;
    font-size: 10px;
}

.inner tbody td {
    padding: 12px;
    border-bottom: 1px solid rgba(203,215,228,.6);
    font-size: 12px;
}

.inner tbody tr:last-child td {
    border-bottom: 0;
}

.inner tbody tr:hover {
    background: rgba(255,255,255,.5);
}

.inner td.url {
    max-width: 300px;
    overflow-wrap: anywhere;
}

.inner td.url a {
    color: #416e9b;
    font-weight: 600;
}

/* =====================================================
   ПОДСВЕТКА СОВПАДЕНИЙ
===================================================== */

.history-row.search-match {
    background: #d9f5df !important;
    outline: 2px solid #65bd7b;
    outline-offset: -2px;
    transition: background .2s ease;
}

.history-row.search-match td {
    background: transparent !important;
}

.history-match {
    padding: 1px 3px;
    border-radius: 3px;
    background: #fff0b8;
    color: #76520b;
    font-weight: 600;
    box-decoration-break: clone;
    -webkit-box-decoration-break: clone;
}

/* =====================================================
   ПАГИНАЦИЯ ИСТОРИИ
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
    border: 0;
    border-radius: 9px;
    background: var(--surface);
    color: #416e9b;
    font-size: 12px;
    font-weight: 650;
    cursor: pointer;
    box-shadow: var(--shadow-out);
    transition: transform .2s, box-shadow .2s;
}

.history-pagination button:hover:not(:disabled) {
    transform: translateY(-2px);
}

.history-pagination button:active:not(:disabled) {
    transform: translateY(1px);
    box-shadow: var(--shadow-in);
}

.history-pagination button:disabled {
    opacity: .4;
    cursor: default;
}

.history-pagination span {
    color: #78889a;
    font-size: 12px;
}

/* =====================================================
   ОСНОВНАЯ ПАГИНАЦИЯ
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
    border: 0;
    border-radius: 10px;
    background: var(--surface);
    color: #65778c;
    font-size: 12px;
    font-weight: 650;
    text-decoration: none;
    box-shadow: var(--shadow-out);
    transition: transform .2s, box-shadow .2s;
}

.main-pagination a:hover {
    transform: translateY(-2px);
    color: var(--accent-dark);
    text-decoration: none;
}

.main-pagination a:active {
    transform: translateY(1px);
    box-shadow: var(--shadow-in);
}

.main-pagination .current {
    background: linear-gradient(145deg, #5c91c1, #376b9c);
    color: #fff;
    box-shadow: 4px 4px 9px rgba(53,91,130,.28), inset 1px 1px 2px rgba(255,255,255,.3);
}

/* =====================================================
   АВТОРИЗАЦИЯ
===================================================== */

.login-page {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 100vh;
    padding: 20px;
    background: var(--bg);
}

.login-box {
    width: 100%;
    max-width: 390px;
    padding: 35px;
    border: 1px solid rgba(255,255,255,.9);
    border-radius: 20px;
    background: var(--surface);
    box-shadow: 12px 12px 25px rgba(139,153,171,.25), -12px -12px 25px rgba(255,255,255,.95);
}

.login-box h1 {
    margin: 0 0 28px;
    color: var(--text);
    font-size: 25px;
    font-weight: 750;
    text-align: center;
}

.login-box label {
    display: block;
    margin-bottom: 18px;
    color: #66788d;
    font-size: 13px;
    font-weight: 650;
}

.login-box input {
    display: block;
    width: 100%;
    height: 45px;
    margin-top: 8px;
    padding: 0 13px;
    border: 0;
    border-radius: 10px;
    outline: none;
    background: var(--surface);
    color: var(--text);
    box-shadow: var(--shadow-in);
    transition: box-shadow .2s;
}

.login-box input:focus {
    box-shadow: var(--shadow-in), 0 0 0 2px rgba(71,125,181,.25);
}

.login-box button {
    width: 100%;
    height: 45px;
    margin-top: 7px;
    border: 0;
    border-radius: 11px;
    background: linear-gradient(145deg, #6096c9, #376d9f);
    color: #fff;
    font-weight: 750;
    cursor: pointer;
    box-shadow: 5px 5px 10px rgba(53,91,130,.23), inset 1px 1px 2px rgba(255,255,255,.3);
    transition: transform .2s, filter .2s;
}

.login-box button:hover {
    filter: brightness(1.07);
    transform: translateY(-2px);
}

.login-box button:active {
    transform: translateY(1px);
    box-shadow: var(--shadow-in);
}

.error {
    padding: 11px 13px;
    border: 1px solid #edcaca;
    border-radius: 9px;
    background: #fbe9e9;
    color: #ae4c4c;
    font-size: 13px;
}

/* =====================================================
   АНИМАЦИЯ
===================================================== */

@media (prefers-reduced-motion: no-preference) {
    .history-content,
    .history-matches {
        animation: elastic-in .35s ease-out;
    }

    .history-main-btn,
    .history-main-btn::after,
    .history-found-toggle,
    .history-found-toggle::after {
        will-change: transform;
    }

    @keyframes elastic-in {
        0% {
            opacity: 0;
            transform: translateY(-8px) scale(.97);
        }
        65% {
            opacity: 1;
            transform: translateY(2px) scale(1.005);
        }
        100% {
            opacity: 1;
            transform: translateY(0) scale(1);
        }
    }
}

/* =====================================================
   АДАПТИВНОСТЬ
===================================================== */

@media (max-width: 700px) {
    .topbar {
        min-height: 57px;
        padding: 0 15px;
    }

    .topbar strong {
        font-size: 15px;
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
    }

    .search button,
    .search a {
        flex: 1;
        padding: 0 12px;
    }

    .meta {
        padding: 12px;
        gap: 7px;
    }

    .table-wrap {
        padding: 4px;
    }

    .history-row > td {
        padding: 10px !important;
    }

    .history-content {
        padding: 10px;
    }

    .history-pagination {
        gap: 8px;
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

.history-found-pages {
    position: fixed;
    z-index: 9999;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(65px, 1fr));
    gap: 6px;
    width: 220px;
    max-width: 80vw;
    padding: 10px;
    border: 1px solid #d3e8dc;
    border-radius: 11px;
    background: #edf8f1;
    box-shadow: 5px 7px 17px rgba(60,90,70,.17);
}

.history-found-pages[hidden] {
    display: none;
}


/* =====================================================
   МОБИЛЬНЫЙ ВИД — КАРТОЧКИ ПОСЕТИТЕЛЕЙ
===================================================== */

@media (max-width: 700px) {

    .table-wrap {
        overflow: visible;
        padding: 8px;
        border-radius: 14px;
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

    table:not(.inner) tbody > tr:not(.history-row) {
        display: flex;
        flex-direction: column;
        width: 100%;
        margin-bottom: 12px;
        padding: 10px;
        border: 1px solid #dce5ee;
        border-radius: 12px;
        background: var(--surface-light);
        box-shadow: 3px 3px 8px rgba(139,153,171,.13),
                    -3px -3px 8px rgba(255,255,255,.8);
    }

    table:not(.inner) tbody > tr:not(.history-row) > td {
        display: block;
        width: 100%;
        min-width: 0;
        padding: 9px 5px;
        border-bottom: 1px solid #e0e7ef;
        overflow-wrap: anywhere;
    }

    table:not(.inner) tbody > tr:not(.history-row) > td:last-child {
        width: 100%;
        min-width: 0;
        padding-top: 12px;
        border-bottom: 0;
    }

    /* Посетитель */
    .identity-edit {
        max-width: 100%;
        width: 100%;
    }

    /* Последняя страница */
    table:not(.inner) td.url {
        max-width: none;
    }

    /* Кнопки истории */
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

    /* Раскрытая история */
    table:not(.inner) tr.history-row {
        width: 100%;
    }

    table:not(.inner) tr.history-row > td {
        width: 100%;
        padding: 8px !important;
    }

    .history-content {
        width: 100%;
        overflow-x: auto;
    }

    .history-content > table {
        min-width: 750px;
    }

    /* Информация над списком */
    .meta {
        align-items: flex-start;
        flex-direction: column;
    }

    .meta a {
        max-width: 100%;
    }


/* Раскрытая история */
table:not(.inner) tr.history-row {
    display: block;
    width: 100%;
    max-width: 100%;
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
    overflow: hidden;
    box-sizing: border-box;
}

.history-content > table.inner {
    display: block;
    width: 100%;
    min-width: 0;
    max-width: 100%;
    table-layout: fixed;
    background: #e8eef5;
    border: 0px;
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
    border: 1px solid #dce5ee;
    border-radius: 10px;
    background: var(--surface-light);
}

.history-content > table.inner tbody > tr > td {
    display: block;
    width: 100%;
    min-width: 0;
    max-width: 100%;
    box-sizing: border-box;
    padding: 7px 4px;
    overflow-wrap: anywhere;
    border-bottom: 1px solid #e0e7ef;
}

.history-content > table.inner tbody > tr > td:last-child {
    border-bottom: 0;
}

/* Подписи полей */
.history-content > table.inner tbody > tr > td:nth-child(1)::before {
    content: "Источник захода";
}

.history-content > table.inner tbody > tr > td:nth-child(2)::before {
    content: "Страница";
}

.history-content > table.inner tbody > tr > td:nth-child(3)::before {
    content: "Начало";
}

.history-content > table.inner tbody > tr > td:nth-child(4)::before {
    content: "Присутствие";
}

.history-content > table.inner tbody > tr > td:nth-child(5)::before {
    content: "Последний сигнал";
}

.history-content > table.inner tbody > tr > td::before {
    display: block;
    margin-bottom: 4px;
    color: var(--muted);
    font-size: 11px;
    font-weight: 600;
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

table:not(.inner) thead {
    display: none;
}

table:not(.inner) tbody > tr:not(.history-row) > td:nth-child(1)::before {
    content: "<?= !$showBots ? 'Браузер' : 'Бот' ?>";
}

table:not(.inner) tbody > tr:not(.history-row) > td:nth-child(2)::before {
    content: "<?= !$showBots ? 'Последняя страница' : 'Запрос' ?>";
}

table:not(.inner) tbody > tr:not(.history-row) > td:nth-child(3)::before {
    content: "<?= !$showBots ? 'Последняя активность' : 'Время запроса' ?>";
}

table:not(.inner) tbody > tr:not(.history-row) > td:nth-child(4)::before {
    content: "Подключений";
}

table:not(.inner) tbody > tr:not(.history-row) > td:nth-child(5)::before {
    content: "Присутствия";
}


table:not(.inner) tbody > tr:not(.history-row) > td:nth-child(6):has(button)::before {
    display: block;
    font-size: 11px;
    font-weight: 700;
    color: #718096;
    margin-bottom: 4px;
}
table:not(.inner) tbody > tr:not(.history-row) > td::before {
    display: block;
    font-size: 11px;
    font-weight: 700;
    color: #718096;
    margin-bottom: 4px;
}


}

@media (max-width: 700px) {
    tr.history-row[hidden] {
        display: none !important;
    }
}
a.active {
    background: #dceafe;
    color: #1d4ed8;
    font-weight: 700;
}
.identity-name {
    align-items: flex-start;
    gap: 2px;
    font-weight: 700;
    color: #15803d;
}
.no-identity-name {
    align-items: flex-start;
    gap: 2px;
    font-weight: 700;
    color: #64748b;
}

.identity-status {
    border-radius: 4px;
    background: #e0f2fe;
    color: #0369a1;
    white-space: nowrap;
    line-height: inherit;
}

.no-identity-status {
    border-radius: 4px;
    background: #e2e8f0;
    color: #64748b;
    white-space: nowrap;
    line-height: inherit;
}

</style>

</body>
</html>