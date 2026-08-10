<?php
declare(strict_types=1);

/**
 * ============================================================
 * ПРИЁМ ЗАЯВОК С ЛЕНДИНГА -> ОТПРАВКА В TELEGRAM
 * ============================================================
 * Классическая схема: HTML-форма (fetch на этот файл) + PHP-скрипт
 * на обычном хостинге (reg.ru и т.п.). Заявка приходит сообщением
 * в Telegram-группу через Bot API - без почты, без внешних библиотек.
 */

// ============================================================
// НАСТРОЙКИ - при необходимости замените
// ============================================================
$TELEGRAM_BOT_TOKEN = '8875663188:AAEx4QsAaQ9HQOHtl3qDLMgjhLPEoBwtY7E';
$TELEGRAM_CHAT_ID   = '-5302644633'; // группа "HR-VECTOR (Заявки с сайта HR-ВЕКТОР)"
$ALLOWED_ORIGIN     = 'https://hr.rta-holding.ru'; // домен, с которого разрешены запросы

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

$text = "🆕 Новая заявка с сайта ({$source})\n\n" .
    "Имя: {$name}\n" .
    "Телефон/e-mail: {$contact}\n" .
    "Компания: " . ($company !== '' ? $company : '-') . "\n" .
    "Вакансия: " . ($vacancy !== '' ? $vacancy : '-');

$result = send_to_telegram($TELEGRAM_BOT_TOKEN, $TELEGRAM_CHAT_ID, $text);

if ($result === true) {
    echo json_encode(['ok' => true]);
} else {
    http_response_code(500);
    error_log('send-lead.php Telegram error: ' . $result);
    // ВРЕМЕННО для диагностики: показываем точный текст ошибки в ответе.
    // После того как форма заработает - верните обратно короткое
    // сообщение (закомментируйте строку ниже и раскомментируйте ту, что после).
    echo json_encode(['error' => $result]);
    // echo json_encode(['error' => 'не удалось отправить заявку, попробуйте позже']);
}

/**
 * Отправляет сообщение в Telegram через Bot API.
 * Возвращает true при успехе или строку с описанием ошибки.
 */
function send_to_telegram(string $token, string $chatId, string $text) {
    $url = "https://api.telegram.org/bot{$token}/sendMessage";
    $payload = http_build_query([
        'chat_id' => $chatId,
        'text' => $text,
    ]);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            return "ошибка соединения с Telegram: {$curlError}";
        }
    } else {
        // Запасной вариант, если на хостинге отключён cURL
        $context = stream_context_create([
            'http' => [
                'method'  => 'POST',
                'header'  => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $payload,
                'timeout' => 10,
            ],
        ]);
        $response = @file_get_contents($url, false, $context);
        if ($response === false) {
            return 'ошибка соединения с Telegram (file_get_contents)';
        }
    }

    $decoded = json_decode($response, true);
    if (!is_array($decoded) || empty($decoded['ok'])) {
        $description = is_array($decoded) ? ($decoded['description'] ?? $response) : $response;
        return "Telegram API вернул ошибку: {$description}";
    }

    return true;
}
