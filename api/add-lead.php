<?php
// ВАЖНО: никаких пробелов и BOM до <?php!
require_once __DIR__ . '/../config.php';

// Перезаписываем заголовок
header('Content-Type: application/json; charset=utf-8');

try {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception('Invalid JSON: ' . json_last_error_msg());
    }

    if (empty($data['name']) || empty($data['contact'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Name and contact required']);
        exit;
    }

    $name    = mb_substr(trim(strip_tags($data['name'])),    0, 150);
    $contact = mb_substr(trim(strip_tags($data['contact'])), 0, 150);
    $message = mb_substr(trim(strip_tags($data['message'] ?? '')), 0, 2000);

    // 1. Сохраняем в MySQL
    $stmt = $pdo->prepare("INSERT INTO leads (name, contact, message) VALUES (?, ?, ?)");
    $stmt->execute([$name, $contact, $message]);
    $leadId = (int)$pdo->lastInsertId();

    // 2. Отправляем в Telegram (РАСКОММЕНТИРОВАЛ)
    $botToken  = TELEGRAM_BOT_TOKEN;
    $chatId    = ADMIN_CHAT_ID;
    $time      = date('d.m.Y H:i:s');

    // Экранируем спецсимволы Markdown Telegram
    $esc = function($s) {
        return str_replace(['_', '*', '[', ']', '(', ')', '~', '`', '>', '#', '+', '-', '=', '|', '{', '}', '.', '!'], '', $s);
    };

    $text = "⚓ Новая заявка с сайта Абордаж ⚓\n\n"
          . "ID: {$leadId}\n"
          . "Имя: {$esc($name)}\n"
          . "Контакт: {$esc($contact)}\n"
          . "Сообщение: " . ($message ? $esc($message) : '—') . "\n"
          . "Время: {$time}";

    $url = "https://api.telegram.org/bot{$botToken}/sendMessage";
    $payload = json_encode([
        'chat_id' => $chatId,
        'text'    => $text
    ]);

    $ctx = stream_context_create([
        'http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/json\r\n",
            'content' => $payload,
            'timeout' => 10,
            'ignore_errors' => true
        ]
    ]);

    $tgResponse = @file_get_contents($url, false, $ctx);
    
    // Логируем ответ Telegram
    if ($tgResponse === false) {
        error_log('Telegram API: connection failed');
    } else {
        $tgData = json_decode($tgResponse, true);
        if (!($tgData['ok'] ?? false)) {
            error_log('Telegram API error: ' . ($tgData['description'] ?? 'unknown'));
        }
    }

    // 3. ВОЗВРАЩАЕМ УСПЕХ ФРОНТЕНДУ (ЭТОГО НЕ ХВАТАЛО!)
    echo json_encode(['ok' => true, 'id' => $leadId]);

} catch (PDOException $e) {
    error_log('Lead DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Database error: ' . $e->getMessage()]);
} catch (Exception $e) {
    error_log('Lead error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}