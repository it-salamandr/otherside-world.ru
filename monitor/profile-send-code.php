<?php
declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/send_email/function.php';

header('Content-Type: application/json; charset=utf-8');

$db = monitor_db();

function response(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);

if (!is_array($data)) {
    response(['ok' => false, 'error' => 'Некорректный запрос.'], 400);
}

$token = (string)($data['token'] ?? '');
$email = trim((string)($data['user_email'] ?? ''));

if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    response(['ok' => false, 'error' => 'Некорректный токен посетителя.'], 400);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    response(['ok' => false, 'error' => 'Укажите корректный email.'], 400);
}

if (mb_strlen($email, 'UTF-8') > 255) {
    response(['ok' => false, 'error' => 'Слишком длинный email.'], 400);
}

$tokenHash = hash('sha256', $token);

$stmt = $db->prepare('
    SELECT id
    FROM monitor_visitors
    WHERE token_hash = ?
    LIMIT 1
');

$stmt->execute([$tokenHash]);

$visitor = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$visitor) {
    response(['ok' => false, 'error' => 'Посетитель не найден.'], 404);
}

$code = str_pad(
    (string)random_int(0, 9999),
    4,
    '0',
    STR_PAD_LEFT
);

$title = 'Код подтверждения профиля';

$text = "Для подтверждения электронной почты в Изнаночке Мира используйте код:\n\n";
$text .= $code;
$text .= "\n\nЕсли вы не запрашивали этот код, просто проигнорируйте письмо.";

try {

    $client_email = $email;

    sendEmailUsePHPMailer(
        $client_email,
        $client_email,
        $title,
        $text
    );

    $stmt = $db->prepare('
        UPDATE monitor_visitors
        SET user_email = ?,
            user_email_code = ?
        WHERE id = ?
    ');

    $stmt->execute([
        $email,
        $code,
        $visitor['id']
    ]);

    response([
        'ok' => true,
        'message' => 'Код подтверждения отправлен.'
    ]);

} catch (Throwable $e) {

    response([
        'ok' => false,
        'error' => 'Не удалось отправить код. Попробуйте позже.'
    ], 500);

}