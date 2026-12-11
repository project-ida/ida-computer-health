<?php
declare(strict_types=1);
require_once __DIR__ . '/health.php';

function read_telegram_credentials(string $path): array {
    $credentials = read_python_credentials($path, ['TELEGRAM_BOT_TOKEN', 'TELEGRAM_CHAT_ID']);
    $token = $credentials['TELEGRAM_BOT_TOKEN'];
    $chat = $credentials['TELEGRAM_CHAT_ID'];
    if (!preg_match('/\A[0-9]+:[a-zA-Z0-9_-]+\z/', $token) ||
        !preg_match('/\A(?:-?[0-9]+|@[a-zA-Z0-9_]+)\z/', $chat)) {
        throw new SetupException('Set a valid TELEGRAM_BOT_TOKEN and TELEGRAM_CHAT_ID in telegram_credentials.py.');
    }
    return ['token' => $token, 'chat' => $chat];
}

function send_telegram_alert(array $credentials, string $message): array {
    $curl = curl_init('https://api.telegram.org/bot' . $credentials['token'] . '/sendMessage');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode([
            'chat_id' => $credentials['chat'], 'text' => $message,
            'link_preview_options' => ['is_disabled' => true],
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_RETURNTRANSFER => true,
    ]);
    $body = curl_exec($curl);
    if ($body === false) {
        // cURL error strings can include the request URL, which contains the bot token.
        return ['error' => 'cURL error ' . curl_errno($curl), 'retry_after' => 0];
    }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $response = json_decode($body, true);
    if ($status >= 200 && $status < 300 && ($response['ok'] ?? null) === true) {
        return ['error' => null, 'retry_after' => 0];
    }
    $retryAfter = $response['parameters']['retry_after'] ?? 0;
    return ['error' => "HTTP $status", 'retry_after' => is_int($retryAfter) ? max(0, $retryAfter) : 0];
}
