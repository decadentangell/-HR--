<?php
declare(strict_types=1);

/**
 * ============================================================
 * ПРИЁМ ЗАЯВОК С ЛЕНДИНГА -> ОТПРАВКА ПИСЬМОМ ЧЕРЕЗ SMTP
 * ============================================================
 * Классическая схема: HTML-форма (fetch на этот файл) + PHP-скрипт
 * на обычном хостинге (reg.ru и т.п.). Никаких внешних библиотек
 * не требуется - письмо отправляется напрямую по протоколу SMTP
 * через вашу почту на домене (mail.ru).
 *
 * ЧТО НУЖНО ЗАПОЛНИТЬ НИЖЕ (блок "НАСТРОЙКИ"):
 *   SMTP_USER / SMTP_PASSWORD - технический почтовый ящик-отправитель
 *   MAIL_TO                   - куда доставлять заявки
 *   ALLOWED_ORIGIN             - адрес вашего сайта
 *
 * КАК ПОЛУЧИТЬ ПАРОЛЬ: если на mail.ru для ящика включена
 * двухфакторная аутентификация - создайте "пароль для внешних
 * приложений" в настройках безопасности почты и используйте его
 * вместо обычного пароля.
 */

// ============================================================
// НАСТРОЙКИ - впишите свои данные
// ============================================================
$SMTP_HOST       = 'smtp.mail.ru';
$SMTP_PORT       = 465; // SSL
$SMTP_USER       = 'hr@rta-holding.ru';           // ваш ящик-отправитель
$SMTP_PASSWORD   = 'ВСТАВЬТЕ_СЮДА_ПАРОЛЬ';        // обычный пароль или пароль приложения
$MAIL_TO         = 'hr@rta-holding.ru';           // куда доставлять заявки
$MAIL_FROM_NAME  = 'Заявки с сайта HR-ВЕКТОР';
$ALLOWED_ORIGIN  = 'https://rta-holding.ru';      // домен, с которого разрешены запросы

// ============================================================
// Дальше можно не редактировать
// ============================================================

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: ' . $ALLOWED_ORIGIN);
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method not allowed']);
    exit;
}

// Форма шлёт JSON через fetch(); на случай обычной HTML-отправки
// (без JS) подстрахуемся и через $_POST тоже.
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

function clean_field($value): string {
    return trim(strip_tags((string)($value ?? '')));
}

$name    = clean_field($data['name'] ?? '');
$contact = clean_field($data['phone'] ?? ($data['contact'] ?? ''));
$company = clean_field($data['company'] ?? '');
$vacancy = clean_field($data['vacancy'] ?? '');
$source  = clean_field($data['formId'] ?? '') ?: 'форма на сайте';

if ($name === '' || $contact === '') {
    http_response_code(400);
    echo json_encode(['error' => 'не заполнены обязательные поля (имя, телефон/email)']);
    exit;
}

$subject = '=?UTF-8?B?' . base64_encode('Новая заявка с сайта HR-ВЕКТОР') . '?=';
$bodyText = "Новая заявка с сайта ({$source})\n\n" .
    "Имя: {$name}\n" .
    "Телефон/e-mail: {$contact}\n" .
    "Компания: " . ($company !== '' ? $company : '-') . "\n" .
    "Вакансия: " . ($vacancy !== '' ? $vacancy : '-') . "\n";

$result = send_via_smtp(
    $SMTP_HOST, $SMTP_PORT, $SMTP_USER, $SMTP_PASSWORD,
    $MAIL_FROM_NAME, $MAIL_TO, $subject, $bodyText
);

if ($result === true) {
    echo json_encode(['ok' => true]);
} else {
    http_response_code(500);
    error_log('send-lead.php SMTP error: ' . $result);
    echo json_encode(['error' => 'не удалось отправить письмо, попробуйте позже']);
}

/**
 * Простой SMTP-клиент без внешних библиотек (AUTH LOGIN поверх SSL).
 * Возвращает true при успехе или строку с описанием ошибки.
 */
function send_via_smtp(
    string $host, int $port, string $user, string $password,
    string $fromName, string $to, string $subject, string $body
) {
    $errno = 0;
    $errstr = '';
    $context = stream_context_create([
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $socket = @stream_socket_client(
        "ssl://{$host}:{$port}", $errno, $errstr, 15,
        STREAM_CLIENT_CONNECT, $context
    );
    if (!$socket) {
        return "не удалось подключиться к SMTP {$host}:{$port} - {$errstr} ({$errno})";
    }
    stream_set_timeout($socket, 15);

    $readResponse = function () use ($socket): string {
        $data = '';
        while (($line = fgets($socket, 515)) !== false) {
            $data .= $line;
            // Многострочный ответ SMTP заканчивается строкой вида "250 ..."
            // (пробел на 4-й позиции), а не "250-..." (дефис = продолжение).
            if (strlen($line) >= 4 && $line[3] === ' ') {
                break;
            }
        }
        return $data;
    };
    $sendCommand = function (string $cmd) use ($socket): void {
        fwrite($socket, $cmd . "\r\n");
    };

    $readResponse(); // приветствие сервера

    $sendCommand('EHLO site.local');
    $readResponse();

    $sendCommand('AUTH LOGIN');
    $readResponse();

    $sendCommand(base64_encode($user));
    $readResponse();

    $sendCommand(base64_encode($password));
    $authResponse = $readResponse();
    if (strpos($authResponse, '235') === false) {
        fclose($socket);
        return 'ошибка авторизации SMTP - проверьте SMTP_USER/SMTP_PASSWORD';
    }

    $sendCommand("MAIL FROM:<{$user}>");
    $readResponse();

    $sendCommand("RCPT TO:<{$to}>");
    $rcptResponse = $readResponse();
    if (strpos($rcptResponse, '250') === false) {
        fclose($socket);
        return 'получатель не принят сервером (проверьте MAIL_TO)';
    }

    $sendCommand('DATA');
    $readResponse();

    $headers = "From: =?UTF-8?B?" . base64_encode($fromName) . "?= <{$user}>\r\n" .
        "To: <{$to}>\r\n" .
        "Subject: {$subject}\r\n" .
        "MIME-Version: 1.0\r\n" .
        "Content-Type: text/plain; charset=UTF-8\r\n" .
        "Content-Transfer-Encoding: base64\r\n";

    $encodedBody = chunk_split(base64_encode($body));
    $sendCommand($headers . "\r\n" . $encodedBody . "\r\n.");
    $dataResponse = $readResponse();

    $sendCommand('QUIT');
    fclose($socket);

    if (strpos($dataResponse, '250') === false) {
        return 'сервер не подтвердил приём письма';
    }
    return true;
}
