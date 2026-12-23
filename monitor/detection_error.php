<?php
declare(strict_types=1);

/*
 * Файловый сборщик ошибок.
 *
 * При подключении через require_once:
 *   - перехватывает PHP warnings/notices/errors;
 *   - перехватывает необработанные исключения;
 *   - перехватывает фатальные ошибки.
 *
 * При прямом POST:
 *   - принимает ошибки из monitor.js;
 *   - сохраняет их в JSON-файлы.
 *
 * MySQL не используется.
 */

if (!defined('DETECTION_ERROR_DIR')) {
    define('DETECTION_ERROR_DIR', __DIR__ . '/errors');
}

if (!defined('DETECTION_ERROR_KEY')) {
    define(
        'DETECTION_ERROR_KEY',
        'NxCx1TefKaBut9vzxYuNxCx1TefKaBut9vzxYueUf4oXlmri'
    );
}

/*
 * Безопасное преобразование значения в строку.
 */
function detection_error_clean($value, int $max = 12000): string
{
    if (is_scalar($value) || $value === null) {
        $value = (string)$value;
    } else {
        $value = json_encode(
            $value,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        if ($value === false) {
            $value = 'Unable to encode value';
        }
    }

    $value = str_replace("\0", '', $value);

    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $max, 'UTF-8');
    }

    return substr($value, 0, $max);
}

/*
 * Получение идентификаторов из cookies.
 */
function detection_error_get_ids(): array
{
    $visitorId = (int)($_COOKIE['om_visitor_id'] ?? 0);
    $visitId = (int)($_COOKIE['om_visit_id'] ?? 0);

    return [
        'visitor_id' => max(0, $visitorId),
        'visit_id' => max(0, $visitId),
    ];
}

/*
 * Запись одного JSON-файла.
 *
 * При наличии ID:
 * errors/{visitor_id}/{visit_id}/1.json
 *
 * При отсутствии ID:
 * errors/unassigned/1.json
 */
function detection_error_write(
    array $error,
    $visitorId = null,
    $visitId = null
): bool {
    $cookieIds = detection_error_get_ids();

    $visitorId = (int)(
        $visitorId ?? ($GLOBALS['DETECTION_VISITOR_ID'] ?? $cookieIds['visitor_id'])
    );

    $visitId = (int)(
        $visitId ?? ($GLOBALS['DETECTION_VISIT_ID'] ?? $cookieIds['visit_id'])
    );

    $base = rtrim(DETECTION_ERROR_DIR, DIRECTORY_SEPARATOR);

    if ($visitorId > 0 && $visitId > 0) {
        $dir = $base .
            DIRECTORY_SEPARATOR . $visitorId .
            DIRECTORY_SEPARATOR . $visitId;
    } else {
        $dir = $base . DIRECTORY_SEPARATOR . 'unassigned';
        $visitorId = 0;
        $visitId = 0;
    }

    if (
        !is_dir($dir) &&
        !@mkdir($dir, 0750, true) &&
        !is_dir($dir)
    ) {
        return false;
    }

    $record = [
        'incident_date' => date('Y-m-d H:i:s'),
        'incident_timestamp' => time(),

        'visitor_id' => $visitorId,
        'visit_id' => $visitId,

        'source' => detection_error_clean(
            $error['source'] ?? 'php',
            40
        ),

        'type' => detection_error_clean(
            $error['type'] ?? 'Error',
            100
        ),

        'error_text' => detection_error_clean(
            $error['error_text'] ?? $error['message'] ?? '',
            12000
        ),

        'request_url' => detection_error_clean(
            $error['request_url'] ??
            $error['url'] ??
            ($_SERVER['REQUEST_URI'] ?? ''),
            4000
        ),

        'http_method' => detection_error_clean(
            $error['http_method'] ??
            $error['method'] ??
            ($_SERVER['REQUEST_METHOD'] ?? ''),
            20
        ),

        'http_status' => (int)(
            $error['http_status'] ??
            $error['status'] ??
            0
        ),

        'file' => detection_error_clean(
            $error['file'] ?? '',
            2000
        ),

        'line' => (int)($error['line'] ?? 0),

        'column' => (int)($error['column'] ?? 0),

        'stack' => detection_error_clean(
            $error['stack'] ?? '',
            20000
        ),

        'details' => $error['details'] ?? null,
    ];

    /*
     * Создаём уникальный номер файла.
     * Режим x не позволяет перезаписать существующий файл.
     */
    $handle = false;
    $path = '';

    for ($n = 1; $n < 1000000; $n++) {
        $path = $dir . DIRECTORY_SEPARATOR . $n . '.json';
        $handle = @fopen($path, 'x');

        if ($handle !== false) {
            break;
        }
    }

    if ($handle === false) {
        return false;
    }

    $json = json_encode(
        $record,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    if ($json === false) {
        fclose($handle);
        @unlink($path);
        return false;
    }

    $locked = flock($handle, LOCK_EX);

    if (!$locked) {
        fclose($handle);
        @unlink($path);
        return false;
    }

    $written = fwrite($handle, $json . PHP_EOL);

    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    if ($written === false) {
        @unlink($path);
        return false;
    }

    return true;
}

/*
 * Ручная запись ошибки из любого PHP-файла.
 *
 * detection_error('Текст ошибки');
 * detection_error('Текст ошибки', ['details' => $data]);
 */
function detection_error(
    string $message,
    array $context = []
): bool {
    $context['error_text'] = $message;
    $context['source'] = $context['source'] ?? 'php';

    return detection_error_write($context);
}

/*
 * Автоматический перехват PHP-ошибок.
 */
function detection_error_install_handlers(): void
{
    static $installed = false;

    if ($installed) {
        return;
    }

    $installed = true;

    /*
     * Warnings, notices, deprecated и остальные ошибки PHP.
     */
    set_error_handler(
        static function (
            int $severity,
            string $message,
            string $file,
            int $line
        ): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }

            detection_error_write([
                'source' => 'php',
                'type' => 'PHP Error ' . $severity,
                'error_text' => $message,
                'file' => $file,
                'line' => $line,
            ]);

            // Не отключаем стандартную обработку PHP.
            return false;
        }
    );

    /*
     * Необработанные исключения.
     */
    set_exception_handler(
        static function (Throwable $exception): void {
            detection_error_write([
                'source' => 'php',
                'type' => get_class($exception),
                'error_text' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'stack' => $exception->getTraceAsString(),
            ]);
        }
    );

   

    /*
     * Фиксация HTTP-ошибок и фатальных ошибок PHP.
     */
    register_shutdown_function(
        static function (): void {

            // 1. HTTP-ошибки 400–599.
            $status = http_response_code();

            if (
                is_int($status) &&
                $status >= 400 &&
                $status <= 599
            ) {
                detection_error_write([
                    'source' => 'php',
                    'type' => 'HTTP ' . $status,
                    'error_text' => 'HTTP ' . $status,
                    'request_url' => $_SERVER['REQUEST_URI'] ?? '',
                    'http_method' => $_SERVER['REQUEST_METHOD'] ?? '',
                    'http_status' => $status,
                    'file' => $_SERVER['SCRIPT_FILENAME'] ?? '',
                ]);
            }

            // 2. Фатальные ошибки PHP.
            $last = error_get_last();

            if (!$last) {
                return;
            }

            $fatalTypes = [
                E_ERROR,
                E_PARSE,
                E_CORE_ERROR,
                E_COMPILE_ERROR,
                E_USER_ERROR,
                E_RECOVERABLE_ERROR,
            ];

            if (!in_array($last['type'], $fatalTypes, true)) {
                return;
            }

            detection_error_write([
                'source' => 'php',
                'type' => 'PHP FATAL ' . $last['type'],
                'error_text' => $last['message'] ?? '',
                'file' => $last['file'] ?? '',
                'line' => $last['line'] ?? 0,
                'stack' => '',
            ]);
        }
    );
}

/*
 * Если файл подключён через require_once —
 * устанавливаем PHP-обработчики и завершаем выполнение файла.
 */
$isDirectRequest = false;

if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $scriptFile = realpath($_SERVER['SCRIPT_FILENAME']);
    $currentFile = realpath(__FILE__);

    $isDirectRequest = (
        $scriptFile !== false &&
        $currentFile !== false &&
        $scriptFile === $currentFile
    );
}

if (!$isDirectRequest) {
    detection_error_install_handlers();
    return;
}

/*
 * НИЖЕ — ОБРАБОТЧИК ПРЯМЫХ HTTP-ЗАПРОСОВ.
 * Ошибки самого сборщика здесь не регистрируются.
 */

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

$allowedOrigins = [
    'https://otherside-world.ru',
    'https://www.otherside-world.ru',
    'null',
];

if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-Detection-Key');
    header('Access-Control-Max-Age: 86400');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function detection_error_response(
    array $data,
    int $status = 200
): never {
    http_response_code($status);

    header('Content-Type: application/json; charset=utf-8');

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    detection_error_response([
        'ok' => false,
        'error' => 'POST required',
    ], 405);
}

/*
 * Проверка ключа.
 */
$key = (string)(
    $_SERVER['HTTP_X_DETECTION_KEY'] ??
    ($_GET['key'] ?? '')
);

if (!hash_equals(DETECTION_ERROR_KEY, $key)) {
    detection_error_response([
        'ok' => false,
        'error' => 'Unauthorized',
    ], 403);
}

/*
 * Получение JSON.
 */
$raw = file_get_contents('php://input');
$payload = json_decode($raw ?: '', true);

if (!is_array($payload)) {
    detection_error_response([
        'ok' => false,
        'error' => 'Invalid JSON',
    ], 400);
}

/*
 * Идентификаторы могут отсутствовать:
 * в этом случае запись попадёт в errors/unassigned.
 */
$visitorId = max(0, (int)($payload['visitor_id'] ?? 0));
$visitId = max(0, (int)($payload['visit_id'] ?? 0));

$errors = (
    isset($payload['errors']) &&
    is_array($payload['errors'])
)
    ? $payload['errors']
    : [$payload];

if (count($errors) > 100) {
    detection_error_response([
        'ok' => false,
        'error' => 'Batch limit exceeded',
    ], 400);
}

/*
 * Сохранение полученных ошибок.
 */
$saved = 0;
$failed = 0;

foreach ($errors as $error) {
    if (!is_array($error)) {
        $failed++;
        continue;
    }

    if (detection_error_write($error, $visitorId, $visitId)) {
        $saved++;
    } else {
        $failed++;
    }
}

detection_error_response([
    'ok' => true,
    'saved' => $saved,
    'failed' => $failed,
]);