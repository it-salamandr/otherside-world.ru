<?php
declare(strict_types=1);
require __DIR__ . '/auth.php';

$error = '';

// Количество часов, которое прибавляется ко всему отображаемому времени.
$TIME_OFFSET_HOURS = 7;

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
    $userName = trim((string)($_POST['user_name'] ?? ''));

    if ($visitorId <= 0) {
        echo json_encode(['ok' => false, 'error' => 'Некорректный ID посетителя']);
        exit;
    }

    if ($userIdRaw !== '' && !ctype_digit($userIdRaw)) {
        echo json_encode(['ok' => false, 'error' => 'user_id должен быть числом']);
        exit;
    }

    $userId = $userIdRaw === '' ? 0 : (int)$userIdRaw;
    $userName = mb_substr($userName, 0, 255);

    $stmt = $db->prepare("
        UPDATE monitor_visitors
        SET user_id = ?, user_name = ?
        WHERE id = ?
    ");
    $stmt->execute([$userId, $userName !== '' ? $userName : null, $visitorId]);

    echo json_encode([
        'ok' => true,
        'user_id' => $userId,
        'user_name' => $userName
    ], JSON_UNESCAPED_UNICODE);

    exit;
}

$q = trim((string)($_GET['q'] ?? ''));

$sql = "SELECT v.*,
        (SELECT COUNT(*) FROM monitor_visits h WHERE h.visitor_id=v.id) AS visits_count,
        (SELECT COALESCE(SUM(h.active_seconds),0) FROM monitor_visits h WHERE h.visitor_id=v.id) AS total_seconds
        FROM monitor_visitors v";

$params = [];

if ($q !== '') {
    if (ctype_digit($q)) {
        $sql .= " WHERE v.id = ? OR v.user_id = ?";
        $params[] = (int)$q;
        $params[] = (int)$q;
    } else {
        $sql .= " WHERE v.browser LIKE ? OR v.os LIKE ? OR v.device LIKE ? OR v.last_url LIKE ? OR v.user_name LIKE ?";
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like, $like);
    }
}

$sql .= " ORDER BY v.last_activity DESC LIMIT 500";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$visitors = $stmt->fetchAll();

function h($v): string {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function display_time($value): string {
    global $TIME_OFFSET_HOURS;

    $value = (string)$value;
    if ($value === '' || $TIME_OFFSET_HOURS === 0) {
        return $value;
    }

    try {
        $date = new DateTimeImmutable($value);
        $date = $date->modify(($TIME_OFFSET_HOURS > 0 ? '+' : '') . $TIME_OFFSET_HOURS . ' hours');
        return $date->format('Y-m-d H:i:s');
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
<input name="q" value="<?=h($q)?>" placeholder="ID, пользователь, браузер или адрес страницы">
<button>Найти</button>
<a href="index.php">Сбросить</a>
</form>

<div class="meta">Посетителей в выборке: <?=count($visitors)?> · обновление списка вручную или через F5</div>

<div class="table-wrap">
<table>
<thead>
<tr>
<th>Посетитель</th>
<th>Последняя страница</th>
<th>Последняя активность</th>
<th>Посещения</th>
<th>Присутствие</th>
<th></th>
</tr>
</thead>
<tbody>

<?php foreach ($visitors as $v): ?>
<?php
$hasIdentity = ((int)$v['user_id'] > 0) || trim((string)$v['user_name']) !== '';
?>
<tr>


<td>
<button
    type="button"
    class="identity-edit"
    data-visitor-id="<?= (int)$v['id'] ?>"
    data-user-id="<?= (int)$v['user_id'] ?>"
    data-user-name="<?=h($v['user_name'])?>"
    title="Нажмите, чтобы изменить данные клиента"
>
<?php if ($hasIdentity): ?>

    <?php if (trim((string)$v['user_name']) !== ''): ?>
        <?=h($v['user_name'])?>
    <?php endif; ?>

    <?php if (trim((string)$v['user_name']) !== ''): ?>
        <small><?php if ((int)$v['user_id'] > 0): ?>
        ID: <?= (int)$v['user_id'] ?>
    <?php endif; ?> · <?=h($v['os'])?> · <?=h($v['device'])?></small>
    <?php endif; ?>
<?php else: ?>
    <?=h($v['browser'])?> <?= sprintf('%03d', (int)$v['id']) ?>
    <small><?=h($v['os'])?> · <?=h($v['device'])?></small>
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
<td><button class="expand" type="button" data-id="<?= (int)$v['id'] ?>">История</button></td>
</tr>

<tr class="history-row" id="history-<?= (int)$v['id'] ?>" hidden>
<td colspan="7"><div class="history-content">Загрузка…</div></td>
</tr>
<?php endforeach; ?>

<?php if (!$visitors): ?>
<tr><td colspan="7" class="empty">Посетителей пока нет</td></tr>
<?php endif; ?>

</tbody>
</table>
</div>
</main>

<script>
var TIME_OFFSET_HOURS = <?= json_encode($TIME_OFFSET_HOURS) ?>;

/* Редактирование user_id и user_name */
document.querySelectorAll('.identity-edit').forEach(function(btn) {
    btn.addEventListener('click', function() {
        var visitorId = this.dataset.visitorId;
        var userId = this.dataset.userId || '';
        var userName = this.dataset.userName || '';

        var newUserId = prompt('ID пользователя (оставьте пустым, если отсутствует):', userId);
        if (newUserId === null) return;

        newUserId = newUserId.trim();

        if (newUserId !== '' && !/^\d+$/.test(newUserId)) {
            alert('ID пользователя должен содержать только цифры');
            return;
        }

        var newUserName = prompt('Имя пользователя:', userName);
        if (newUserName === null) return;

        var form = new URLSearchParams();
        form.append('action', 'update_identity');
        form.append('visitor_id', visitorId);
        form.append('user_id', newUserId);
        form.append('user_name', newUserName.trim());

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

/* Открытие истории */
document.querySelectorAll('.expand').forEach(function(btn) {
    btn.addEventListener('click', function() {
        var id = this.dataset.id;
        var row = document.getElementById('history-' + id);

        if (!row.hidden) {
            row.hidden = true;
            return;
        }

        row.hidden = false;

        if (!row.dataset.loaded) {
            loadHistory(id, 1);
        }
    });
});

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

        var html = '<table class="inner"><thead><tr>' +
            '<th>Источник перехода</th>' +
            '<th>Страница</th>' +
            '<th>Начало</th>' +
            '<th>Присутствие</th>' +
            '<th>Последний сигнал</th>' +
            '</tr></thead><tbody>';

        html += data.visits.map(function(v) {
            var source = v.http_referer
                ? '<a target="_blank" rel="noopener" href="' + esc(v.http_referer) + '">' + esc(v.http_referer) + '</a>'
                : '<span>Прямой вход</span>';

            return '<tr>' +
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
    })
    .catch(function() {
        box.textContent = 'Не удалось загрузить историю';
    });
}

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

/* Прибавление заданного количества часов к дате/времени истории */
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
        Number(match[1]), Number(match[2]) - 1, Number(match[3]),
        Number(match[4]), Number(match[5]), Number(match[6])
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
</script>

<style>
.identity-edit {
    display: block;
    padding: 0;
    border: 0;
    background: transparent;
    color: inherit;
    text-align: left;
    cursor: pointer;
    font: inherit;
}

.identity-edit:hover {
    text-decoration: underline;
}

.identity-edit small {
    display: block;
}

.history-pagination {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 15px;
    padding: 14px 0 5px;
}

.history-pagination button {
    padding: 6px 12px;
    cursor: pointer;
}

.history-pagination button:disabled {
    opacity: 0.4;
    cursor: default;
}

.history-pagination span {
    font-size: 13px;
}
</style>

</body>
</html>