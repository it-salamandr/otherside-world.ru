<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Vladivostok');

$root = dirname(__DIR__);

require_once $root . '/config.php';
require_once $root . '/send_email/function.php';

/*
 * Защита от параллельного запуска.
 */
$lockHandle = fopen(__DIR__ . '/.notifications_cron.lock', 'c');

if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    exit("Already running\n");
}

register_shutdown_function(static function () use ($lockHandle): void {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
});

try {
    $db = monitor_db();
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec("SET time_zone = '+10:00'");

    $stmt = $db->query("
        SELECT *
        FROM monitor_chat_notification_settings
        WHERE new_users = 1
           OR public_messages = 1
           OR private_messages = 1
    ");

    $settingsList = $stmt->fetchAll();

    $sent = 0;
    $skipped = 0;

    foreach ($settingsList as $settings) {
        $userId = (int)$settings['user_id'];

        try {
            $now = time();

            $stage = (int)$settings['throttle_stage'];

            $lockedUntil = !empty($settings['locked_until'])
                ? strtotime((string)$settings['locked_until'])
                : 0;

            /*
             * Этап 1: часовая блокировка.
             *
             * Пока час не закончился — ничего не отправляем.
             * После окончания часа разрешаем отправку.
             */
            $sendAfterHour = false;

            if ($stage === 1) {
                if ($lockedUntil > 0 && $now < $lockedUntil) {
                    $skipped++;
                    continue;
                }

                $sendAfterHour = true;
            }

            /*
             * Этап 2: суточная блокировка.
             */
            if ($stage === 2) {
                if ($lockedUntil > 0 && $now < $lockedUntil) {
                    $skipped++;
                    continue;
                }

                // Сутки закончились — разрешаем новый цикл.
                $stmt = $db->prepare("
                    UPDATE monitor_chat_notification_settings
                    SET throttle_stage = 0,
                        first_hour_mark = 0,
                        locked_until = NULL
                    WHERE user_id = ?
                ");

                $stmt->execute([$userId]);

                $stage = 0;
            }

            /*
             * Актуальный email пользователя.
             */
            $stmt = $db->prepare("
                SELECT user_email
                FROM monitor_visitors
                WHERE user_id = ?
                  AND user_email IS NOT NULL
                  AND user_email <> ''
                ORDER BY last_activity DESC
                LIMIT 1
            ");
            $stmt->execute([$userId]);

            $email = trim((string)$stmt->fetchColumn());

            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $skipped++;
                continue;
            }
			
			/*
 * Если пользователь был активен именно в чате
 * за последние 15 минут — пропускаем уведомление.
 */
$stmt = $db->prepare("
    SELECT 1
    FROM monitor_chat_sessions
    WHERE user_id = ?
      AND updated_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
    LIMIT 1
");

$stmt->execute([$userId]);

if ($stmt->fetchColumn()) {
    $skipped++;
    continue;
}

            $lines = [];

            /*
             * Новые участники.
             */
            if ((int)$settings['new_users'] === 1) {
                $stmt = $db->prepare("
                    SELECT COUNT(DISTINCT user_id)
                    FROM monitor_visitors
                    WHERE user_id > ?
                      AND user_id > 0
                      AND user_id <> ?
                      AND user_email IS NOT NULL
                      AND user_email <> ''
                ");
                $stmt->execute([
                    (int)$settings['last_new_user_id'],
                    $userId
                ]);

                $count = (int)$stmt->fetchColumn();

                if ($count > 0) {
                    $lines[] = 'Новые участники: +' . $count;
                }
            }

            /*
             * Сообщения общей группы.
             */
            if ((int)$settings['public_messages'] === 1) {
                $stmt = $db->prepare("
                    SELECT COALESCE(last_read_id, 0)
                    FROM monitor_chat_reads
                    WHERE user_id = ?
                      AND dialog_id = 0
                    LIMIT 1
                ");
                $stmt->execute([$userId]);

                $lastReadId = (int)$stmt->fetchColumn();

                $publicCursor = max(
                    $lastReadId,
                    (int)$settings['last_public_message_id']
                );

                $stmt = $db->prepare("
                    SELECT COUNT(*)
                    FROM monitor_chat_messages
                    WHERE recipient_id = 0
                      AND sender_id <> ?
                      AND id > ?
                ");
                $stmt->execute([$userId, $publicCursor]);

                $count = (int)$stmt->fetchColumn();

                if ($count > 0) {
                    $lines[] = 'Сообщения в общую группу: +' . $count;
                }
            }

            /*
             * Личные сообщения.
             */
            if ((int)$settings['private_messages'] === 1) {
                $stmt = $db->prepare("
                    SELECT COUNT(*)
                    FROM monitor_chat_messages
                    WHERE recipient_id = ?
                      AND sender_id <> ?
                      AND id > ?
                ");
                $stmt->execute([
                    $userId,
                    $userId,
                    (int)$settings['last_private_message_id']
                ]);

                $count = (int)$stmt->fetchColumn();

                if ($count > 0) {
                    $lines[] = 'Личные сообщения: +' . $count;
                }
            }

            /*
             * Нет новых событий.
             */
            if (!$lines) {

                // Час закончился, но событий нет.
                // Начинаем суточную блокировку от окончания часа.
                if ($sendAfterHour) {
                    $nextUnlock = ($lockedUntil > 0 ? $lockedUntil : $now) + 86400;

                    $stmt = $db->prepare("
                        UPDATE monitor_chat_notification_settings
                        SET throttle_stage = 2,
                            first_hour_mark = 1,
                            locked_until = ?
                        WHERE user_id = ?
                    ");

                    $stmt->execute([
                        date('Y-m-d H:i:s', $nextUnlock),
                        $userId
                    ]);
                }

                $skipped++;
                continue;
            }

            /*
             * Отправка письма.
             */
            $subject = 'Уведомление Изнаночки Мира';

            $body = "В чате Изнаночки Мира изменения:\n\n"
                . implode("\n", $lines)
                . "\n\nОткройте чат, чтобы посмотреть сообщения или пообщаться с новыми участниками:\n"
                . "https://otherside-world.ru/chat.html";

            $mailResult = sendEmailUsePHPMailer(
                $email,
                'noreply@otherside-world.ru',
                $subject,
                $body
            );

            if ($mailResult === false) {
                error_log("[CHAT NOTIFICATIONS] Не удалось отправить письмо user_id={$userId}");
                continue;
            }

            /*
             * Письмо отправлено.
             * Фиксируем обработанные события.
             */
            $lastNewUserId = (int)$settings['last_new_user_id'];
            $lastPublicId = (int)$settings['last_public_message_id'];
            $lastPrivateId = (int)$settings['last_private_message_id'];

            if ((int)$settings['new_users'] === 1) {
                $lastNewUserId = (int)$db->query("
                    SELECT COALESCE(MAX(user_id), 0)
                    FROM monitor_visitors
                    WHERE user_id > 0
                ")->fetchColumn();
            }

            if ((int)$settings['public_messages'] === 1) {
                $stmt = $db->prepare("
                    SELECT COALESCE(MAX(id), 0)
                    FROM monitor_chat_messages
                    WHERE recipient_id = 0
                      AND sender_id <> ?
                ");
                $stmt->execute([$userId]);
                $lastPublicId = (int)$stmt->fetchColumn();
            }

            if ((int)$settings['private_messages'] === 1) {
                $stmt = $db->prepare("
                    SELECT COALESCE(MAX(id), 0)
                    FROM monitor_chat_messages
                    WHERE recipient_id = ?
                      AND sender_id <> ?
                ");
                $stmt->execute([$userId, $userId]);
                $lastPrivateId = (int)$stmt->fetchColumn();
            }

            /*
             * После обычной отправки:
             * блокировка на 1 час.
             *
             * После отправки по окончании часа:
             * блокировка на 24 часа.
             */
            if ($sendAfterHour) {
                $nextStage = 2;
                $nextMark = 1;
                $nextUnlock = $now + 86400;
            } else {
                $nextStage = 1;
                $nextMark = 0;
                $nextUnlock = $now + 3600;
            }

            $stmt = $db->prepare("
                UPDATE monitor_chat_notification_settings
                SET
                    last_new_user_id = ?,
                    last_public_message_id = ?,
                    last_private_message_id = ?,
                    last_sent_at = NOW(),
                    first_hour_mark = ?,
                    throttle_stage = ?,
                    locked_until = ?
                WHERE user_id = ?
            ");

            $stmt->execute([
                $lastNewUserId,
                $lastPublicId,
                $lastPrivateId,
                $nextMark,
                $nextStage,
                date('Y-m-d H:i:s', $nextUnlock),
                $userId
            ]);

            $sent++;

        } catch (Throwable $e) {
            error_log(
                '[CHAT NOTIFICATIONS] user_id=' . $userId
                . ': ' . $e->getMessage()
            );
        }
    }

    echo "OK: sent={$sent}; skipped={$skipped}\n";

} catch (Throwable $e) {
    error_log('[CHAT NOTIFICATIONS CRON] ' . $e->getMessage());
    http_response_code(500);
    echo "ERROR\n";
}