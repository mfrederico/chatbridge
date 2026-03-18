<?php
/**
 * Discord Gateway Bot — listens for messages and forwards them to the ChatBridge webhook.
 *
 * Usage: php test/discord-bot.php
 *
 * Reads config from test/config.ini. Connects to Discord's WebSocket gateway,
 * listens for MESSAGE_CREATE/UPDATE/DELETE events, and POSTs them to the local
 * test server's /api/webhook endpoint.
 *
 * Requirements: PHP 8.1+ with sockets extension (built-in on most installs).
 */

$configFile = __DIR__ . '/config.ini';
if (!file_exists($configFile)) {
    die("ERROR: test/config.ini not found. Copy config.example.ini and fill in your Discord credentials.\n");
}

$config = parse_ini_file($configFile, true);

$botToken = $config['discord']['bot_token'] ?? '';
$guildId  = $config['discord']['guild_id'] ?? '';
$webhookUrl = $config['bot']['webhook_url'] ?? 'http://localhost:8899/api/webhook';

if (!$botToken) {
    die("ERROR: discord.bot_token is empty in config.ini\n");
}

echo "╔══════════════════════════════════════════════╗\n";
echo "║  ChatBridge Discord Gateway Bot              ║\n";
echo "╠══════════════════════════════════════════════╣\n";
echo "║  Guild: " . str_pad($guildId ?: '(all)', 36) . "║\n";
echo "║  Webhook: " . str_pad($webhookUrl, 34) . "║\n";
echo "╚══════════════════════════════════════════════╝\n\n";

// ── Get Gateway URL ─────────────────────────────────────────────
echo "[*] Fetching gateway URL...\n";
$gatewayInfo = discordApi('GET', '/gateway/bot', $botToken);
$gatewayUrl  = $gatewayInfo['url'] ?? 'wss://gateway.discord.gg';
$gatewayUrl .= '/?v=10&encoding=json';
echo "[+] Gateway: {$gatewayUrl}\n";

// ── Get Bot User ID (to ignore our own messages) ────────────────
$me = discordApi('GET', '/users/@me', $botToken);
$botUserId = $me['id'] ?? null;
$disc = $me['discriminator'] ?? '0';
echo "[+] Bot user: {$me['username']}#{$disc} (ID: {$botUserId})\n\n";

// ── WebSocket Connection ────────────────────────────────────────
$heartbeatInterval = null;
$lastSequence = null;
$sessionId = null;
$resumeUrl = null;

function wsConnect(string $url): mixed
{
    $parsed = parse_url($url);
    $host   = $parsed['host'];
    $path   = ($parsed['path'] ?? '/') . '?' . ($parsed['query'] ?? '');
    $port   = 443;

    $ctx = stream_context_create(['ssl' => [
        'verify_peer'      => true,
        'verify_peer_name' => true,
    ]]);

    $sock = stream_socket_client("ssl://{$host}:{$port}", $errno, $errstr, 30, STREAM_CLIENT_CONNECT, $ctx);
    if (!$sock) {
        die("WebSocket connect failed: {$errstr} ({$errno})\n");
    }

    // WebSocket handshake
    $key = base64_encode(random_bytes(16));
    $headers = "GET {$path} HTTP/1.1\r\n"
        . "Host: {$host}\r\n"
        . "Upgrade: websocket\r\n"
        . "Connection: Upgrade\r\n"
        . "Sec-WebSocket-Key: {$key}\r\n"
        . "Sec-WebSocket-Version: 13\r\n"
        . "\r\n";

    fwrite($sock, $headers);

    // Read handshake response
    $response = '';
    while (($line = fgets($sock)) !== false) {
        $response .= $line;
        if ($line === "\r\n") break;
    }

    if (!str_contains($response, '101')) {
        die("WebSocket handshake failed:\n{$response}\n");
    }

    stream_set_blocking($sock, false);
    return $sock;
}

function wsSend($sock, array $data): void
{
    $json = json_encode($data);
    $len  = strlen($json);
    $mask = random_bytes(4);

    // Build frame: FIN + text opcode
    $frame = chr(0x81);

    if ($len < 126) {
        $frame .= chr(0x80 | $len);
    } elseif ($len < 65536) {
        $frame .= chr(0x80 | 126) . pack('n', $len);
    } else {
        $frame .= chr(0x80 | 127) . pack('J', $len);
    }

    $frame .= $mask;
    for ($i = 0; $i < $len; $i++) {
        $frame .= $json[$i] ^ $mask[$i % 4];
    }

    fwrite($sock, $frame);
}

function wsRead($sock): ?string
{
    $header = fread($sock, 2);
    if (!$header || strlen($header) < 2) return null;

    $opcode  = ord($header[0]) & 0x0F;
    $masked  = (ord($header[1]) & 0x80) !== 0;
    $payloadLen = ord($header[1]) & 0x7F;

    if ($payloadLen === 126) {
        $ext = fread($sock, 2);
        if (strlen($ext) < 2) return null;
        $payloadLen = unpack('n', $ext)[1];
    } elseif ($payloadLen === 127) {
        $ext = fread($sock, 8);
        if (strlen($ext) < 8) return null;
        $payloadLen = unpack('J', $ext)[1];
    }

    $maskKey = '';
    if ($masked) {
        $maskKey = fread($sock, 4);
    }

    $data = '';
    $remaining = $payloadLen;
    while ($remaining > 0) {
        $chunk = fread($sock, min($remaining, 8192));
        if ($chunk === false || $chunk === '') {
            usleep(1000);
            continue;
        }
        $data .= $chunk;
        $remaining -= strlen($chunk);
    }

    if ($masked && $maskKey) {
        for ($i = 0; $i < strlen($data); $i++) {
            $data[$i] = $data[$i] ^ $maskKey[$i % 4];
        }
    }

    // Close frame
    if ($opcode === 8) {
        $code = strlen($data) >= 2 ? unpack('n', substr($data, 0, 2))[1] : 0;
        echo "[!] Server close frame: code={$code}\n";
        return null;
    }

    // Ping → Pong
    if ($opcode === 9) {
        $pong = chr(0x8A) . chr(0x80 | strlen($data)) . random_bytes(4);
        for ($i = 0; $i < strlen($data); $i++) {
            $pong .= $data[$i] ^ $pong[2 + ($i % 4)];
        }
        fwrite($sock, $pong);
        return null;
    }

    return $data;
}

function discordApi(string $method, string $endpoint, string $token): array
{
    $url  = "https://discord.com/api/v10{$endpoint}";
    $opts = [
        'http' => [
            'method'  => $method,
            'header'  => "Authorization: Bot {$token}\r\nUser-Agent: ChatBridge-Bot/1.0\r\n",
            'timeout' => 15,
            'ignore_errors' => true,
        ],
    ];
    $res = file_get_contents($url, false, stream_context_create($opts));
    return json_decode($res, true) ?? [];
}

function forwardToWebhook(string $webhookUrl, array $event): void
{
    $json = json_encode($event);
    $opts = [
        'http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/json\r\n",
            'content' => $json,
            'timeout' => 10,
            'ignore_errors' => true,
        ],
    ];
    $res = @file_get_contents($webhookUrl, false, stream_context_create($opts));
    $decoded = json_decode($res, true);
    $status = $decoded['bridged'] ?? ($decoded['ok'] ?? false);
    echo "    → webhook: " . ($status ? 'bridged' : 'skipped') . "\n";
}

// ── Load channel name map ────────────────────────────────────────
$channelNames = []; // channel_id → channel_name
echo "[*] Loading channel list...\n";
$guildChannels = discordApi('GET', "/guilds/{$guildId}/channels", $botToken);
foreach ($guildChannels as $ch) {
    if (($ch['type'] ?? -1) === 0) { // text channels only
        $channelNames[$ch['id']] = $ch['name'];
        echo "    #{$ch['name']} → {$ch['id']}\n";
    }
}
echo "[+] " . count($channelNames) . " text channels loaded\n\n";

// ── Main Loop ───────────────────────────────────────────────────
$sock = wsConnect($gatewayUrl);
echo "[+] Connected to gateway\n";

$lastHeartbeat = 0;
$heartbeatAcked = true;

while (true) {
    $payload = wsRead($sock);

    if ($payload !== null) {
        $event = json_decode($payload, true);
        if (!$event) continue;

        $op = $event['op'] ?? -1;
        $t  = $event['t'] ?? null;
        $d  = $event['d'] ?? [];

        if (isset($event['s'])) {
            $lastSequence = $event['s'];
        }

        switch ($op) {
            case 10: // Hello — start heartbeating
                $heartbeatInterval = $d['heartbeat_interval'] / 1000;
                echo "[+] Heartbeat interval: {$d['heartbeat_interval']}ms\n";

                // Send Identify
                wsSend($sock, [
                    'op' => 2,
                    'd'  => [
                        'token'   => $botToken,
                        'intents' => (1 << 9) | (1 << 15), // GUILD_MESSAGES + MESSAGE_CONTENT
                        'properties' => [
                            'os'      => PHP_OS,
                            'browser' => 'ChatBridge',
                            'device'  => 'ChatBridge',
                        ],
                    ],
                ]);
                echo "[+] Identify sent\n";
                break;

            case 11: // Heartbeat ACK
                $heartbeatAcked = true;
                break;

            case 0: // Dispatch
                switch ($t) {
                    case 'READY':
                        $sessionId = $d['session_id'] ?? null;
                        $resumeUrl = $d['resume_gateway_url'] ?? null;
                        echo "[+] READY — session: {$sessionId}\n";
                        echo "[*] Listening for messages...\n\n";
                        break;

                    case 'MESSAGE_CREATE':
                    case 'MESSAGE_UPDATE':
                    case 'MESSAGE_DELETE':
                        // Skip our own messages
                        $authorId = $d['author']['id'] ?? '';
                        if ($authorId === $botUserId) break;
                        if (!empty($d['author']['bot'])) break;

                        // Skip DMs (no guild_id)
                        if (empty($d['guild_id'])) break;

                        // Filter by guild if configured
                        if ($guildId && ($d['guild_id'] ?? '') !== $guildId) break;

                        $author  = $d['author']['global_name'] ?? $d['author']['username'] ?? 'Unknown';
                        $content = $d['content'] ?? '';
                        $msgId   = $d['id'] ?? '';
                        $chId    = $d['channel_id'] ?? '';

                        $chName = $channelNames[$chId] ?? $chId;
                        echo "[{$t}] #{$chName} {$author}: " . substr($content, 0, 80) . "\n";

                        // Inject channel name so the webhook doesn't need to call Discord API
                        $d['_channel_name'] = $chName;

                        // Forward full event to webhook
                        forwardToWebhook($webhookUrl, ['t' => $t, 'd' => $d]);
                        break;
                }
                break;

            case 7: // Reconnect
                echo "[!] Server requested reconnect\n";
                fclose($sock);
                $sock = wsConnect($resumeUrl ?? $gatewayUrl);
                wsSend($sock, [
                    'op' => 6,
                    'd'  => [
                        'token'      => $botToken,
                        'session_id' => $sessionId,
                        'seq'        => $lastSequence,
                    ],
                ]);
                echo "[+] Resume sent\n";
                break;

            case 9: // Invalid session
                echo "[!] Invalid session, re-identifying...\n";
                sleep(rand(1, 5));
                wsSend($sock, [
                    'op' => 2,
                    'd'  => [
                        'token'   => $botToken,
                        'intents' => (1 << 9) | (1 << 15),
                        'properties' => [
                            'os'      => PHP_OS,
                            'browser' => 'ChatBridge',
                            'device'  => 'ChatBridge',
                        ],
                    ],
                ]);
                break;
        }
    }

    // Heartbeat
    if ($heartbeatInterval && (microtime(true) - $lastHeartbeat) >= $heartbeatInterval) {
        if (!$heartbeatAcked && $lastHeartbeat > 0) {
            echo "[!] Heartbeat not ACKed, reconnecting...\n";
            fclose($sock);
            $sock = wsConnect($resumeUrl ?? $gatewayUrl);
            wsSend($sock, [
                'op' => 6,
                'd'  => [
                    'token'      => $botToken,
                    'session_id' => $sessionId,
                    'seq'        => $lastSequence,
                ],
            ]);
            $heartbeatAcked = true;
        }

        wsSend($sock, ['op' => 1, 'd' => $lastSequence]);
        $lastHeartbeat = microtime(true);
        $heartbeatAcked = false;
    }

    usleep(50000); // 50ms poll
}
