<?php
/**
 * Test API for the ChatBridge test client.
 * Run: php -S localhost:8899 -t test/ test/router.php
 *
 * Supports mock adapter (default) or real adapters via config.ini
 */

require_once __DIR__ . '/../src/Contracts/PlatformAdapter.php';
require_once __DIR__ . '/../src/Contracts/InboundEvent.php';
require_once __DIR__ . '/../src/Contracts/InboundFile.php';
require_once __DIR__ . '/../src/Adapters/MockAdapter.php';
require_once __DIR__ . '/../src/Adapters/DiscordAdapter.php';
require_once __DIR__ . '/../src/Adapters/SlackAdapter.php';
require_once __DIR__ . '/../src/Adapters/TelegramAdapter.php';
require_once __DIR__ . '/../src/SyncMap.php';
require_once __DIR__ . '/../src/TenantScope.php';
require_once __DIR__ . '/../src/Bridge.php';

use ChatBridge\Bridge;
use ChatBridge\Adapters\MockAdapter;
use ChatBridge\Adapters\DiscordAdapter;
use ChatBridge\Adapters\SlackAdapter;
use ChatBridge\Adapters\TelegramAdapter;

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: GET, POST, DELETE, PATCH');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ── Config ──────────────────────────────────────────────────────
$configFile = __DIR__ . '/config.ini';
$config = file_exists($configFile) ? parse_ini_file($configFile, true) : [];

$cacheDir = __DIR__ . '/cache';
if (!is_dir($cacheDir)) {
    mkdir($cacheDir, 0755, true);
}

$tenantId     = $config['bridge']['tenant'] ?? ($_GET['tenant'] ?? 'demo');
$adapterType  = $config['bridge']['adapter'] ?? 'mock';
$syncDb       = "{$cacheDir}/{$tenantId}-sync.sqlite";
$mockDb       = "{$cacheDir}/{$tenantId}-mock.sqlite";
$localDb      = "{$cacheDir}/{$tenantId}-local.sqlite";

// ── Build adapter from config ───────────────────────────────────
$mockAdapter = null; // only set for mock mode

switch ($adapterType) {
    case 'discord':
        $dc = $config['discord'] ?? [];
        $adapter = new DiscordAdapter(
            $dc['bot_token'] ?? '',
            $dc['public_key'] ?? null,
            $dc['guild_id'] ?? null,
        );
        // Seed adapter channel cache from config (channelid_{name} = {id})
        // This avoids needing to call the Discord API at startup
        foreach ($dc as $key => $val) {
            if (str_starts_with($key, 'channelid_')) {
                $chName = substr($key, 10); // strip "channelid_"
                $adapter->mapChannel($chName, $val);
            }
        }
        // Try loading from API too (supplements config, may fail in built-in server)
        if (!empty($dc['guild_id'])) {
            try { $adapter->loadChannels(); } catch (\Throwable $e) {}
        }
        break;

    case 'slack':
        $sl = $config['slack'] ?? [];
        $adapter = new SlackAdapter(
            $sl['bot_token'] ?? '',
            $sl['signing_secret'] ?? null,
        );
        try { $adapter->loadChannels(); } catch (\Throwable $e) {}
        break;

    case 'telegram':
        $tg = $config['telegram'] ?? [];
        $adapter = new TelegramAdapter(
            $tg['bot_token'] ?? '',
            $tg['secret_token'] ?? null,
        );
        // Map channels from config (telegram requires manual mapping)
        foreach ($tg as $key => $val) {
            if (str_starts_with($key, 'channel_')) {
                $name = substr($key, 8); // strip "channel_"
                $adapter->mapChannel($name, $val);
            }
        }
        break;

    default: // mock
        $adapterType = 'mock';
        $mockAdapter = new MockAdapter($mockDb);
        $adapter = $mockAdapter;
        break;
}

// ── Build channel map from config ────────────────────────────────
// Supports channel_{local} = {external} entries in any adapter section
$channelMap = [];
$adapterConfig = $config[$adapterType] ?? [];
foreach ($adapterConfig as $key => $val) {
    if (str_starts_with($key, 'channel_')) {
        $localName = substr($key, 8); // strip "channel_"
        $channelMap[$localName] = $val;
    }
}

// ── Bridge instance ─────────────────────────────────────────────
$bridge = new Bridge($tenantId, $adapter, $syncDb, $channelMap);

// ── Local message store (simulates the host app's DB) ───────────
$localPdo = new PDO("sqlite:{$localDb}", null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$localPdo->exec("
    CREATE TABLE IF NOT EXISTS local_messages (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        channel     TEXT NOT NULL,
        author      TEXT NOT NULL DEFAULT 'You',
        content     TEXT NOT NULL DEFAULT '',
        filename    TEXT DEFAULT NULL,
        mime        TEXT DEFAULT NULL,
        file_b64    TEXT DEFAULT NULL,
        is_deleted  INTEGER NOT NULL DEFAULT 0,
        external_id TEXT DEFAULT NULL,
        created_at  TEXT NOT NULL DEFAULT (datetime('now'))
    )
");

// ── Routing ─────────────────────────────────────────────────────
$path   = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

try {
    match (true) {

        // Config info (so the UI knows what adapter is active)
        $method === 'GET' && $path === '/api/config' => (function () use ($tenantId, $adapterType, $channelMap) {
            // Return configured channels, or defaults
            $channels = !empty($channelMap) ? array_keys($channelMap) : ['general', 'shipping', 'assembly'];
            echo json_encode([
                'ok'       => true,
                'tenant'   => $tenantId,
                'adapter'  => $adapterType,
                'is_live'  => $adapterType !== 'mock',
                'channels' => $channels,
                'channel_map' => $channelMap,
            ]);
        })(),

        // List local messages
        $method === 'GET' && $path === '/api/local/messages' => (function () use ($localPdo) {
            $channel = $_GET['channel'] ?? 'general';
            $after   = (int) ($_GET['after'] ?? 0);
            $stmt = $localPdo->prepare(
                "SELECT * FROM local_messages WHERE channel = ? AND id > ? AND is_deleted = 0 ORDER BY id ASC"
            );
            $stmt->execute([$channel, $after]);
            echo json_encode(['ok' => true, 'messages' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        })(),

        // Send local message → bridge relays to external
        $method === 'POST' && $path === '/api/local/send' => (function () use ($localPdo, $bridge) {
            $input   = json_decode(file_get_contents('php://input'), true);
            $channel = $input['channel'] ?? 'general';
            $content = $input['content'] ?? '';
            $author  = $input['author']  ?? 'You';

            $stmt = $localPdo->prepare(
                "INSERT INTO local_messages (channel, author, content) VALUES (?, ?, ?)"
            );
            $stmt->execute([$channel, $author, $content]);
            $localId = (string) $localPdo->lastInsertId();

            $extId = $bridge->relay($channel, $localId, $content, $author);

            if ($extId) {
                $stmt = $localPdo->prepare("UPDATE local_messages SET external_id = ? WHERE id = ?");
                $stmt->execute([$extId, $localId]);
            }

            echo json_encode(['ok' => true, 'id' => $localId, 'external_id' => $extId]);
        })(),

        // Send local file → bridge relays to external
        $method === 'POST' && $path === '/api/local/upload' => (function () use ($localPdo, $bridge) {
            $input    = json_decode(file_get_contents('php://input'), true);
            $channel  = $input['channel']  ?? 'general';
            $author   = $input['author']   ?? 'You';
            $caption  = $input['caption']  ?? '';
            $filename = $input['filename'] ?? 'file';
            $mime     = $input['mime']     ?? 'application/octet-stream';
            $fileB64  = $input['file_b64'] ?? '';

            $stmt = $localPdo->prepare(
                "INSERT INTO local_messages (channel, author, content, filename, mime, file_b64) VALUES (?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([$channel, $author, $caption, $filename, $mime, $fileB64]);
            $localId = (string) $localPdo->lastInsertId();

            $extId = $bridge->relayFile($channel, $localId, $filename, $mime, base64_decode($fileB64), "**{$author}**: {$caption}");

            echo json_encode(['ok' => true, 'id' => $localId, 'external_id' => $extId]);
        })(),

        // Edit local message → bridge relays edit
        $method === 'PATCH' && $path === '/api/local/edit' => (function () use ($localPdo, $bridge) {
            $input   = json_decode(file_get_contents('php://input'), true);
            $id      = $input['id'] ?? 0;
            $content = $input['content'] ?? '';
            $channel = $input['channel'] ?? 'general';
            $author  = $input['author']  ?? 'You';

            $stmt = $localPdo->prepare("UPDATE local_messages SET content = ? WHERE id = ?");
            $stmt->execute([$content, $id]);

            $bridge->relayEdit($channel, (string) $id, $content, $author);
            echo json_encode(['ok' => true]);
        })(),

        // Delete local message → bridge relays delete
        $method === 'DELETE' && $path === '/api/local/delete' => (function () use ($localPdo, $bridge) {
            $input   = json_decode(file_get_contents('php://input'), true);
            $id      = $input['id'] ?? 0;
            $channel = $input['channel'] ?? 'general';

            $stmt = $localPdo->prepare("UPDATE local_messages SET is_deleted = 1 WHERE id = ?");
            $stmt->execute([$id]);

            $bridge->relayDelete($channel, (string) $id);
            echo json_encode(['ok' => true]);
        })(),

        // List mock external messages (only works in mock mode)
        $method === 'GET' && $path === '/api/external/messages' => (function () use ($mockAdapter, $tenantId, $adapterType) {
            if ($adapterType !== 'mock' || !$mockAdapter) {
                echo json_encode(['ok' => true, 'messages' => [], 'note' => "External panel not available in {$adapterType} mode — check your real {$adapterType} channel"]);
                return;
            }
            $channel = $_GET['channel'] ?? 'general';
            $after   = (int) ($_GET['after'] ?? 0);
            $extChannel = "{$tenantId}-{$channel}";
            $messages = $mockAdapter->getMessages($extChannel, $after);
            echo json_encode(['ok' => true, 'messages' => $messages, 'ext_channel' => $extChannel]);
        })(),

        // Send from external → bridge receives inbound → stores locally
        $method === 'POST' && $path === '/api/external/send' => (function () use ($localPdo, $bridge, $tenantId, $adapterType) {
            $input   = json_decode(file_get_contents('php://input'), true);
            $channel = $input['channel'] ?? 'general';
            $content = $input['content'] ?? '';
            $author  = $input['author']  ?? 'External User';

            $extChannel = "{$tenantId}-{$channel}";
            $fakeId = 'ext-' . uniqid();
            $webhook = json_encode([
                'id'        => $fakeId,
                'channel'   => $extChannel,
                'content'   => $content,
                'author'    => $author,
                'author_id' => 'ext-user-1',
                'type'      => 'create',
            ]);

            $result = $bridge->receive([], $webhook);

            if ($result) {
                $stmt = $localPdo->prepare(
                    "INSERT INTO local_messages (channel, author, content, external_id) VALUES (?, ?, ?, ?)"
                );
                $stmt->execute([$result['channel'], $result['author'], $result['text'], $result['external_id']]);
                $localId = (string) $localPdo->lastInsertId();
                $bridge->confirmReceived($result['external_id'], $localId);

                echo json_encode(['ok' => true, 'bridged' => true, 'local_id' => $localId]);
            } else {
                echo json_encode(['ok' => true, 'bridged' => false, 'reason' => 'rejected by bridge']);
            }
        })(),

        // Send file from external → bridge receives inbound
        $method === 'POST' && $path === '/api/external/upload' => (function () use ($localPdo, $bridge, $tenantId) {
            $input    = json_decode(file_get_contents('php://input'), true);
            $channel  = $input['channel']  ?? 'general';
            $author   = $input['author']   ?? 'External User';
            $caption  = $input['caption']  ?? '';
            $filename = $input['filename'] ?? 'file';
            $mime     = $input['mime']     ?? 'application/octet-stream';
            $fileB64  = $input['file_b64'] ?? '';

            $extChannel = "{$tenantId}-{$channel}";
            $fakeId = 'ext-' . uniqid();
            $webhook = json_encode([
                'id'        => $fakeId,
                'channel'   => $extChannel,
                'content'   => $caption,
                'author'    => $author,
                'author_id' => 'ext-user-1',
                'type'      => 'create',
                'filename'  => $filename,
                'mime'      => $mime,
                'file_b64'  => $fileB64,
            ]);

            $result = $bridge->receive([], $webhook);

            if ($result) {
                $stmt = $localPdo->prepare(
                    "INSERT INTO local_messages (channel, author, content, filename, mime, file_b64, external_id) VALUES (?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([$result['channel'], $result['author'], $result['text'], $filename, $mime, $fileB64, $result['external_id']]);
                $localId = (string) $localPdo->lastInsertId();
                $bridge->confirmReceived($result['external_id'], $localId);

                echo json_encode(['ok' => true, 'bridged' => true, 'local_id' => $localId]);
            } else {
                echo json_encode(['ok' => true, 'bridged' => false]);
            }
        })(),

        // Debug: show adapter channel cache + bridge config
        $method === 'GET' && $path === '/api/debug' => (function () use ($adapter, $adapterType, $channelMap, $tenantId, $bridge) {
            $channels = [];
            if (method_exists($adapter, 'loadChannels')) {
                try { $channels = $adapter->loadChannels(); } catch (\Throwable $e) { $channels = ['error' => $e->getMessage()]; }
            }
            echo json_encode([
                'ok' => true,
                'adapter' => $adapterType,
                'tenant' => $tenantId,
                'channel_map' => $channelMap,
                'discord_channels' => $channels,
                'scope_test' => [
                    'cannonwms_to_ext' => $bridge->scope()->externalChannel('cannonwms'),
                    'dev-cannonwms_to_local' => $bridge->scope()->localChannel('dev-cannonwms'),
                ],
            ], JSON_PRETTY_PRINT);
        })(),

        // Inbound webhook from real platforms (Discord/Slack/Telegram post here)
        $method === 'POST' && $path === '/api/webhook' => (function () use ($localPdo, $bridge, $adapter, $adapterType) {
            $body = file_get_contents('php://input');
            $headers = getallheaders();

            // Slack URL verification challenge
            if ($adapterType === 'slack' && $adapter instanceof SlackAdapter) {
                $challenge = $adapter->getChallenge($body);
                if ($challenge) {
                    header('Content-Type: text/plain');
                    echo $challenge;
                    return;
                }
            }

            // Debug: parse the event manually to see what's happening
            $event = $adapter->parse($headers, $body);
            $debugInfo = [
                'event_parsed' => $event !== null,
                'event_channel' => $event->channel ?? null,
                'event_id' => $event->id ?? null,
                'event_author' => $event->author ?? null,
                'scope_resolved' => $event ? $bridge->scope()->localChannel($event->channel) : null,
            ];

            $result = $bridge->receive($headers, $body);

            if ($result) {
                // Download first attachment if present
                $filename = null;
                $mime = null;
                $fileB64 = null;
                if (!empty($result['files'])) {
                    $file = $result['files'][0]; // first file
                    try {
                        $downloaded = $adapter->downloadFile($file->url);
                        $filename = $file->filename ?: $downloaded['filename'];
                        $mime = $file->mime ?: $downloaded['mime'];
                        $fileB64 = base64_encode($downloaded['data']);
                    } catch (\Throwable $e) {
                        // Download failed — store message without attachment
                        error_log("File download failed: " . $e->getMessage());
                    }
                }

                $stmt = $localPdo->prepare(
                    "INSERT INTO local_messages (channel, author, content, filename, mime, file_b64, external_id) VALUES (?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([$result['channel'], $result['author'], $result['text'], $filename, $mime, $fileB64, $result['external_id']]);
                $localId = (string) $localPdo->lastInsertId();
                $bridge->confirmReceived($result['external_id'], $localId);

                echo json_encode(['ok' => true, 'bridged' => true, 'local_id' => $localId, 'has_file' => $filename !== null, 'debug' => $debugInfo]);
            } else {
                echo json_encode(['ok' => true, 'bridged' => false, 'debug' => $debugInfo]);
            }
        })(),

        // Reset test data
        $method === 'POST' && $path === '/api/reset' => (function () use ($cacheDir, $tenantId) {
            foreach (glob("{$cacheDir}/{$tenantId}-*.sqlite") as $f) {
                unlink($f);
            }
            echo json_encode(['ok' => true, 'message' => 'All test data cleared']);
        })(),

        default => (function () {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Not found']);
        })(),
    };
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
}
