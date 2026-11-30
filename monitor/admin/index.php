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
<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Мониторинг — вход</title>
<link rel="icon" type="image/png" href="/modules/iznanochka_mira.ico"><link rel="stylesheet" href="style.css"></head><body class="login-page">
<form class="login-box" method="post"><h1>Мониторинг</h1><?php if ($error): ?><p class="error"><?=htmlspecialchars($error)?></p><?php endif; ?>
<label>Логин<input name="username" required autocomplete="username"></label>
<label>Пароль<input type="password" name="password" required autocomplete="current-password"></label>
<button name="login" value="1">Войти</button></form></body></html>
<?php
exit;
endif;

$db = monitor_db();
$q = trim((string)($_GET['q'] ?? ''));
$sql = "SELECT v.*,
        (SELECT COUNT(*) FROM monitor_visits h WHERE h.visitor_id=v.id) AS visits_count,
        (SELECT COALESCE(SUM(h.active_seconds),0) FROM monitor_visits h WHERE h.visitor_id=v.id) AS total_seconds
        FROM monitor_visitors v";
$params = [];
if ($q !== '') {
    if (ctype_digit($q)) {
        $sql .= " WHERE v.id = ?";
        $params[] = (int)$q;
    } else {
        $sql .= " WHERE v.browser LIKE ? OR v.os LIKE ? OR v.device LIKE ? OR v.last_url LIKE ?";
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like);
    }
}
$sql .= " ORDER BY v.last_activity DESC LIMIT 500";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$visitors = $stmt->fetchAll();

function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function duration(int $seconds): string {
    if ($seconds < 60) return $seconds . ' сек.';
    $m = intdiv($seconds, 60); $s = $seconds % 60;
    if ($m < 60) return $m . ' мин. ' . $s . ' сек.';
    return intdiv($m, 60) . ' ч. ' . ($m % 60) . ' мин.';
}
?>
<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Мониторинг посетителей</title><link rel="icon" type="image/png" href="/modules/iznanochka_mira.ico"><link rel="stylesheet" href="style.css"></head><body>
<header class="topbar"><strong>Мониторинг посетителей</strong><nav><a href="?logout=1">Выйти</a></nav></header>
<main class="wrap">
<form class="search" method="get"><input name="q" value="<?=h($q)?>" placeholder="ID, браузер, ОС или адрес страницы"><button>Найти</button><a href="index.php">Сбросить</a></form>
<div class="meta">Посетителей в выборке: <?=count($visitors)?> · обновление списка вручную или через F5</div>
<div class="table-wrap"><table><thead><tr><th>ID</th><th>Браузер / устройство</th><th>Последняя страница</th><th>Последняя активность</th><th>Посещения</th><th>Активное время</th><th></th></tr></thead><tbody>
<?php foreach ($visitors as $v): ?>
<tr>
<td class="id">#<?= (int)$v['id'] ?></td>
<td><?=h($v['browser'])?><small><?=h($v['os'])?> · <?=h($v['device'])?></small></td>
<td class="url"><a href="<?=h($v['last_url'])?>" target="_blank" rel="noopener"><?=h($v['last_title'] ?: $v['last_url'])?></a><small><?=h($v['last_url'])?></small></td>
<td><?=h($v['last_activity'])?></td><td><?= (int)$v['visits_count'] ?></td><td><?=h(duration((int)$v['total_seconds']))?></td>
<td><button class="expand" type="button" data-id="<?= (int)$v['id'] ?>">История</button></td>
</tr><tr class="history-row" id="history-<?= (int)$v['id'] ?>" hidden><td colspan="7"><div class="history-content">Загрузка…</div></td></tr>
<?php endforeach; ?>
<?php if (!$visitors): ?><tr><td colspan="7" class="empty">Посетителей пока нет</td></tr><?php endif; ?>
</tbody></table></div></main>
<script>
document.querySelectorAll('.expand').forEach(function(btn){
  btn.addEventListener('click', function(){
    var id=this.dataset.id, row=document.getElementById('history-'+id), box=row.querySelector('.history-content');
    if(!row.hidden){row.hidden=true;return;}
    row.hidden=false;
    if(row.dataset.loaded==='1') return;
    box.textContent='Загрузка…';
    fetch('visitor.php?id='+encodeURIComponent(id),{credentials:'same-origin'})
      .then(function(r){if(!r.ok)throw new Error();return r.json();})
      .then(function(data){
        row.dataset.loaded='1';
        if(!data.visits.length){box.textContent='История посещений отсутствует';return;}
        box.innerHTML='<table class="inner"><thead><tr><th>Страница</th><th>Начало</th><th>Активное время</th><th>Последний сигнал</th></tr></thead><tbody>'+
          data.visits.map(function(v){return '<tr><td><a target="_blank" rel="noopener" href="'+esc(v.url)+'">'+esc(v.page_title)+'</a><small>'+esc(v.url)+'</small></td><td>'+esc(v.started_at)+'</td><td>'+fmt(v.active_seconds)+'</td><td>'+esc(v.last_ping)+'</td></tr>';}).join('')+
          '</tbody></table>';
      }).catch(function(){box.textContent='Не удалось загрузить историю';});
  });
});
function esc(s){return String(s||'').replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}
function fmt(n){n=Number(n)||0;if(n<60)return n+' сек.';return Math.floor(n/60)+' мин. '+n%60+' сек.';}
</script></body></html>
