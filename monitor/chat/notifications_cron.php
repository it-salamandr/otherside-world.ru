<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Vladivostok');

$root = dirname(__DIR__);

require_once $root . '/config.php';
require_once $root . '/send_email/function.php';

/*
 * Защита от параллельного запуска.
 * При завершении процесса блокировка освобождается автоматически.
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
            // Получаем актуальный email пользователя.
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

            $lines = [];

            $newUserCount = 0;
            $publicCount = 0;
            $privateCount = 0;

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

                $newUserCount = (int)$stmt->fetchColumn();

                if ($newUserCount > 0) {
                    $lines[] = 'Новые участники: +' . $newUserCount;
                }
            }

            /*
             * Сообщения в общей группе.
             * Только непрочитанные сообщения, появившиеся
             * после последнего уведомления.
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

                $publicCount = (int)$stmt->fetchColumn();

                if ($publicCount > 0) {
                    $lines[] = 'Сообщения в общую группу: +' . $publicCount;
                }
            }

            /*
             * Личные сообщения.
             * Считаем все входящие сообщения от остальных пользователей,
             * независимо от того, прочитаны они или нет.
             * Повторно уже учтённые сообщения не считаем.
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

                $privateCount = (int)$stmt->fetchColumn();

                if ($privateCount > 0) {
                    $lines[] = 'Личные сообщения: +' . $privateCount;
                }
            }

            // Нечего отправлять.
            if (!$lines) {
                $skipped++;
                continue;
            }

            /*
             * Анти-DDoS / ограничение частоты писем.
             *
             * stage 0 — обычное состояние.
             * stage 1 — ожидание окончания первого часа.
             * stage 2 — ожидание окончания суток.
             */
            $now = time();

            $lastSent = !empty($settings['last_sent_at'])
                ? strtotime((string)$settings['last_sent_at'])
                : 0;

            $stage = (int)$settings['throttle_stage'];
            $firstHourMark = (int)$settings['first_hour_mark'];

            $lockedUntil = !empty($settings['locked_until'])
                ? strtotime((string)$settings['locked_until'])
                : 0;

            $releasedStage = 0;

            if ($lastSent > 0 && $now - $lastSent >= 86400) {
                // Прошли сутки — отправляем и сбрасываем ограничение.
                $releasedStage = 3;

            } elseif ($stage > 0 && $lockedUntil > 0) {
                if ($now < $lockedUntil) {
                    $skipped++;
                    continue;
                }

                // Срок блокировки истёк.
                $releasedStage = $stage;

            } elseif ($lastSent > 0 && $now - $lastSent < 3600) {
                // Повторная отправка в течение часа:
                // откладываем до окончания часа.
                $unlock = $lastSent + 3600;

                $stmt = $db->prepare("
                    UPDATE monitor_chat_notification_settings
                    SET throttle_stage = 1,
                        locked_until = ?
                    WHERE user_id = ?
                ");
                $stmt->execute([
                    date('Y-m-d H:i:s', $unlock),
                    $userId
                ]);

                $skipped++;
                continue;

            } elseif (
                $lastSent > 0 &&
                $firstHourMark === 1 &&
                $now - $lastSent < 86400
            ) {
                // Уже было отложенное уведомление в течение часа:
                // следующее разрешаем только через сутки.
                $unlock = $lastSent + 86400;

                $stmt = $db->prepare("
                    UPDATE monitor_chat_notification_settings
                    SET throttle_stage = 2,
                        locked_until = ?
                    WHERE user_id = ?
                ");
                $stmt->execute([
                    date('Y-m-d H:i:s', $unlock),
                    $userId
                ]);

                $skipped++;
                continue;
            }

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
             * Сохраняем позиции, чтобы не повторять старые события.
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

            if ($releasedStage === 1) {
                $firstHourMark = 1;
            } elseif ($releasedStage === 2 || $releasedStage === 3) {
                $firstHourMark = 0;
            }

            $stmt = $db->prepare("
                UPDATE monitor_chat_notification_settings
                SET
                    last_new_user_id = ?,
                    last_public_message_id = ?,
                    last_private_message_id = ?,
                    last_sent_at = NOW(),
                    first_hour_mark = ?,
                    throttle_stage = 0,
                    locked_until = NULL
                WHERE user_id = ?
            ");

            $stmt->execute([
                $lastNewUserId,
                $lastPublicId,
                $lastPrivateId,
                $firstHourMark,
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
