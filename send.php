<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');

/* ==========================================================================
   НАСТРОЙКИ TELEGRAM-БОТА (заполнить перед загрузкой на хостинг)
   ========================================================================== */
// Токен бота от @BotFather (никогда не размещать во фронтенде HTML/JS)
$botToken = 'ЗАМЕНИТЬ_НА_ТОКЕН_БОТА';

// ID чата, группы или канала, куда будут приходить заявки (например: '123456789' или '-1001234567890')
$chatId = 'ЗАМЕНИТЬ_НА_CHAT_ID';

// Минимальное время заполнения формы (в секундах) для отсечения спам-ботов
$minFillSeconds = 2;

/* ==========================================================================
   ОБРАБОТКА ЗАПРОСА
   ========================================================================== */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'ok' => false,
        'error' => 'Метод не поддерживается'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawBody = file_get_contents('php://input');
$data = json_decode($rawBody ?: '', true);

if (!is_array($data)) {
    $data = $_POST;
}

$honeypot = trim((string)($data['website'] ?? ''));
if ($honeypot !== '') {
    // Тихо отсекаем бота, не отправляя сообщение в Telegram
    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

$formStartedAt = isset($data['form_started_at']) ? (int)$data['form_started_at'] : 0;
if ($formStartedAt > 0 && (time() - $formStartedAt) < $minFillSeconds) {
    http_response_code(429);
    echo json_encode([
        'ok' => false,
        'error' => 'Подождите пару секунд и повторите отправку заявки.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$consent = !empty($data['consent']);
if (!$consent) {
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'error' => 'Необходимо согласие на обработку персональных данных (152-ФЗ).'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$phoneRaw = trim((string)($data['phone'] ?? ''));
$phoneDigits = preg_replace('/\D+/', '', $phoneRaw);

if (!is_string($phoneDigits) || strlen($phoneDigits) !== 11 || ($phoneDigits[0] !== '7' && $phoneDigits[0] !== '8')) {
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'error' => 'Укажите корректный номер телефона в формате +7 (XXX) XXX-XX-XX.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$cleanText = static function ($value, int $maxLength = 500): string {
    $text = trim(strip_tags((string)$value));
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $maxLength, 'UTF-8');
    }
    return substr($text, 0, $maxLength);
};

$contactMethod = $cleanText($data['contact_method'] ?? 'Звонок', 50);
$source        = $cleanText($data['source'] ?? 'Сайт', 120);
$service       = $cleanText($data['service'] ?? '', 200);
$calcTotal     = $cleanText($data['calc_total'] ?? '', 60);
$calcSummary   = $cleanText($data['calc_summary'] ?? '', 1000);

$lines = [
    'Новая заявка — Ритуальное бюро «Грааль»',
    'Источник: ' . $source,
    'Телефон: ' . $cleanText($phoneRaw, 30),
    'Способ связи: ' . $contactMethod,
];

if ($service !== '') {
    $lines[] = 'Услуга: ' . $service;
}
if ($calcTotal !== '') {
    $lines[] = 'Ориентировочная сумма: ' . $calcTotal;
}
if ($calcSummary !== '') {
    $lines[] = "Параметры расчёта:\n" . $calcSummary;
}

$lines[] = 'Время (сервер): ' . date('d.m.Y H:i');
$message = implode("\n", $lines);

if ($botToken === 'ЗАМЕНИТЬ_НА_ТОКЕН_БОТА' || $chatId === 'ЗАМЕНИТЬ_НА_CHAT_ID') {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => 'На сервере не указаны $botToken и $chatId в файле send.php.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$telegramUrl = 'https://api.telegram.org/bot' . urlencode($botToken) . '/sendMessage';
$postPayload = [
    'chat_id' => $chatId,
    'text' => $message,
    'disable_web_page_preview' => true
];

$responseBody = false;
$httpCode = 0;

if (function_exists('curl_init')) {
    $ch = curl_init($telegramUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($postPayload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5
    ]);
    $responseBody = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
} else {
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query($postPayload),
            'timeout' => 10,
            'ignore_errors' => true
        ]
    ]);
    $responseBody = @file_get_contents($telegramUrl, false, $context);
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $matches)) {
        $httpCode = (int)$matches[1];
    }
}

$tgResult = is_string($responseBody) ? json_decode($responseBody, true) : null;

if ($httpCode >= 200 && $httpCode < 300 && is_array($tgResult) && !empty($tgResult['ok'])) {
    echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(502);
echo json_encode([
    'ok' => false,
    'error' => 'Не удалось передать заявку в Telegram. Пожалуйста, позвоните по номеру +7 (980) 522-88-80.'
], JSON_UNESCAPED_UNICODE);
