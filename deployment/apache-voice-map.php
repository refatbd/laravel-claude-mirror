<?php

declare(strict_types=1);

function authorizeVoiceUpgrade(string $line, array $config): string
{
    $fields = explode('^', rtrim($line, "\r\n"), 4);
    if (count($fields) !== 3) {
        return 'NULL';
    }

    [$origin, $path, $cookies] = array_map('rawurldecode', $fields);
    if ($origin !== $config['origin']
        || preg_match('#\A/api/ws/(?:speech_to_text/voice_stream|voice/webrtc/organizations/[a-f0-9-]{36}/chat_conversations/[a-f0-9-]{36})\z#i', $path) !== 1
        || strlen($cookies) > 8192
        || preg_match('/[\x00-\x1F\x7F]/', $cookies) === 1) {
        return 'NULL';
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => [
                'Origin: ' . $origin,
                'Cookie: ' . $cookies,
                'X-Claude-Voice-Key: ' . $config['key'],
                'X-Claude-Voice-Path: ' . $path,
                'Connection: close',
            ],
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => 3,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $response = @fopen($config['origin'] . '/__claude_voice_authorize', 'rb', false, $context);
    if ($response === false) {
        return 'NULL';
    }

    $headers = stream_get_meta_data($response)['wrapper_data'] ?? [];
    fclose($response);
    if (!preg_match('#^HTTP/\S+ 204(?:\s|$)#', $headers[0] ?? '')) {
        return 'NULL';
    }

    foreach ($headers as $header) {
        if (preg_match('/\AX-Claude-Voice-Cookie:\s*(sessionKey=[\x20-\x7E]{1,8000})\z/i', $header, $matches) === 1) {
            return $matches[1];
        }
    }

    return 'NULL';
}

$config = json_decode(file_get_contents(__DIR__ . '/apache-voice.json'), true, flags: JSON_THROW_ON_ERROR);
while (($line = fgets(STDIN)) !== false) {
    try {
        $result = authorizeVoiceUpgrade($line, $config);
    } catch (Throwable) {
        $result = 'NULL';
    }
    fwrite(STDOUT, $result . "\n");
    fflush(STDOUT);
}
