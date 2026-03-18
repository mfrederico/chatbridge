<?php

namespace ChatBridge\Adapters;

use ChatBridge\Contracts\InboundEvent;
use ChatBridge\Contracts\InboundFile;
use ChatBridge\Contracts\PlatformAdapter;

/**
 * Discord adapter using Bot API + webhooks.
 *
 * Setup:
 *   1. Create a Discord bot at https://discord.com/developers/applications
 *   2. Enable MESSAGE_CONTENT intent
 *   3. Invite bot to your server with permissions: Send Messages, Attach Files, Read Messages, Manage Messages
 *   4. Set up a webhook URL pointing to your app's bridge endpoint
 *
 * The bot token is used for outbound (sending). Inbound uses Discord's
 * webhook events (Interactions endpoint or a gateway bot — your choice).
 */
class DiscordAdapter implements PlatformAdapter
{
    private const API_BASE = 'https://discord.com/api/v10';

    private string $botToken;
    private ?string $publicKey;
    private ?string $guildId;

    /** @var array<string, string> channel name → channel ID cache */
    private array $channelCache = [];

    /**
     * @param string      $botToken  Discord bot token
     * @param string|null $publicKey Application public key (for webhook verification)
     * @param string|null $guildId   Server/guild ID (for channel creation/lookup)
     */
    public function __construct(string $botToken, ?string $publicKey = null, ?string $guildId = null)
    {
        $this->botToken  = $botToken;
        $this->publicKey = $publicKey;
        $this->guildId   = $guildId;
    }

    public function send(string $channel, string $text): string
    {
        $channelId = $this->resolveChannel($channel);
        $response  = $this->api("POST", "/channels/{$channelId}/messages", [
            'content' => $this->truncate($text, 2000),
        ]);
        return (string) $response['id'];
    }

    public function sendFile(string $channel, string $filename, string $mime, string $data, string $text = ''): string
    {
        $channelId = $this->resolveChannel($channel);

        // Discord file upload uses multipart/form-data
        $boundary = bin2hex(random_bytes(16));
        $body = '';

        // JSON payload part (for the message content)
        if ($text !== '') {
            $body .= "--{$boundary}\r\n";
            $body .= "Content-Disposition: form-data; name=\"payload_json\"\r\n";
            $body .= "Content-Type: application/json\r\n\r\n";
            $body .= json_encode(['content' => $this->truncate($text, 2000)]) . "\r\n";
        }

        // File part
        $body .= "--{$boundary}\r\n";
        $body .= "Content-Disposition: form-data; name=\"files[0]\"; filename=\"{$filename}\"\r\n";
        $body .= "Content-Type: {$mime}\r\n\r\n";
        $body .= $data . "\r\n";
        $body .= "--{$boundary}--\r\n";

        $response = $this->request("POST", "/channels/{$channelId}/messages", $body, [
            "Content-Type: multipart/form-data; boundary={$boundary}",
        ]);

        return (string) $response['id'];
    }

    public function edit(string $channel, string $externalMsgId, string $text): bool
    {
        $channelId = $this->resolveChannel($channel);
        $this->api("PATCH", "/channels/{$channelId}/messages/{$externalMsgId}", [
            'content' => $this->truncate($text, 2000),
        ]);
        return true;
    }

    public function delete(string $channel, string $externalMsgId): bool
    {
        $channelId = $this->resolveChannel($channel);
        $this->api("DELETE", "/channels/{$channelId}/messages/{$externalMsgId}");
        return true;
    }

    public function parse(array $headers, string $body): ?InboundEvent
    {
        $payload = json_decode($body, true);
        if (!$payload) {
            return null;
        }

        // Discord gateway events (forwarded by your bot process)
        // Expected format: the raw gateway dispatch event
        $type = $payload['t'] ?? null;
        $data = $payload['d'] ?? $payload;

        // Skip bot messages to avoid echo loops at the adapter level too
        if (!empty($data['author']['bot'])) {
            return null;
        }

        return match ($type) {
            'MESSAGE_CREATE' => $this->parseCreate($data),
            'MESSAGE_UPDATE' => $this->parseEdit($data),
            'MESSAGE_DELETE' => $this->parseDelete($data),
            default => $this->parseCreate($data), // direct webhook payload
        };
    }

    public function verify(array $headers, string $body): bool
    {
        if (!$this->publicKey) {
            return true; // no verification configured
        }

        $signature = $headers['X-Signature-Ed25519'] ?? $headers['x-signature-ed25519'] ?? '';
        $timestamp = $headers['X-Signature-Timestamp'] ?? $headers['x-signature-timestamp'] ?? '';

        if (!$signature || !$timestamp) {
            return false;
        }

        $message = $timestamp . $body;

        return sodium_crypto_sign_verify_detached(
            hex2bin($signature),
            $message,
            hex2bin($this->publicKey)
        );
    }

    public function createChannel(string $name): string
    {
        if (!$this->guildId) {
            throw new \RuntimeException('Guild ID required to create channels');
        }

        $response = $this->api("POST", "/guilds/{$this->guildId}/channels", [
            'name' => $this->sanitizeChannelName($name),
            'type' => 0, // text channel
        ]);

        $id = (string) $response['id'];
        $this->channelCache[$name] = $id;

        return $id;
    }

    /**
     * Download a file from a Discord CDN URL.
     */
    public function downloadFile(string $url): array
    {
        $ctx = stream_context_create(['http' => [
            'header' => "User-Agent: ChatBridge/1.0\r\n",
            'timeout' => 30,
        ]]);

        $data = file_get_contents($url, false, $ctx);
        if ($data === false) {
            throw new \RuntimeException("Failed to download: {$url}");
        }

        $filename = basename(parse_url($url, PHP_URL_PATH));
        $mime = 'application/octet-stream';

        // Try to get mime from response headers
        if (isset($http_response_header)) {
            foreach ($http_response_header as $h) {
                if (stripos($h, 'content-type:') === 0) {
                    $mime = trim(substr($h, 13));
                    break;
                }
            }
        }

        return ['data' => $data, 'mime' => $mime, 'filename' => $filename];
    }

    /**
     * Pre-load channel name → ID mappings (call once at setup or cache).
     */
    public function loadChannels(): array
    {
        if (!$this->guildId) {
            return [];
        }

        $channels = $this->api("GET", "/guilds/{$this->guildId}/channels");
        foreach ($channels as $ch) {
            if (($ch['type'] ?? -1) === 0) { // text channels only
                $this->channelCache[$ch['name']] = (string) $ch['id'];
            }
        }

        return $this->channelCache;
    }

    /**
     * Manually map a channel name to an ID.
     */
    public function mapChannel(string $name, string $id): void
    {
        $this->channelCache[$name] = $id;
    }

    // ── Internals ───────────────────────────────────────────────

    private function parseCreate(array $data): ?InboundEvent
    {
        if (empty($data['id']) || empty($data['channel_id'])) {
            return null;
        }

        $files = [];
        foreach ($data['attachments'] ?? [] as $att) {
            $files[] = new InboundFile(
                url: $att['url'],
                filename: $att['filename'] ?? 'file',
                mime: $att['content_type'] ?? 'application/octet-stream',
                size: $att['size'] ?? 0,
            );
        }

        // Resolve channel name from ID (reverse lookup, with gateway bot hint)
        $channelName = $this->resolveChannelName($data['channel_id'], $data['_channel_name'] ?? null);

        return new InboundEvent(
            type: InboundEvent::TYPE_CREATE,
            id: (string) $data['id'],
            channel: $channelName,
            author: $data['author']['global_name'] ?? $data['author']['username'] ?? 'Unknown',
            authorId: (string) ($data['author']['id'] ?? ''),
            text: $data['content'] ?? '',
            files: $files,
        );
    }

    private function parseEdit(array $data): ?InboundEvent
    {
        if (empty($data['id']) || empty($data['channel_id'])) {
            return null;
        }

        $channelName = $this->resolveChannelName($data['channel_id'], $data['_channel_name'] ?? null);

        return new InboundEvent(
            type: InboundEvent::TYPE_EDIT,
            id: (string) $data['id'],
            channel: $channelName,
            author: $data['author']['global_name'] ?? $data['author']['username'] ?? 'Unknown',
            authorId: (string) ($data['author']['id'] ?? ''),
            text: $data['content'] ?? '',
        );
    }

    private function parseDelete(array $data): ?InboundEvent
    {
        if (empty($data['id'])) {
            return null;
        }

        $channelName = $this->resolveChannelName($data['channel_id'] ?? '', $data['_channel_name'] ?? null);

        return new InboundEvent(
            type: InboundEvent::TYPE_DELETE,
            id: (string) $data['id'],
            channel: $channelName,
            author: '',
            authorId: '',
            text: '',
        );
    }

    /**
     * Resolve a channel name or ID to a Discord channel ID.
     */
    private function resolveChannel(string $channel): string
    {
        // Already a numeric ID
        if (ctype_digit($channel)) {
            return $channel;
        }

        // Check cache
        if (isset($this->channelCache[$channel])) {
            return $this->channelCache[$channel];
        }

        // Try loading from guild (always attempt if not found)
        if ($this->guildId) {
            try {
                $this->loadChannels();
            } catch (\Throwable $e) {
                // API may be unreachable
            }
            if (isset($this->channelCache[$channel])) {
                return $this->channelCache[$channel];
            }
        }

        throw new \RuntimeException("Cannot resolve Discord channel: {$channel}");
    }

    /**
     * Reverse lookup: channel ID → name.
     * Accepts optional hint (e.g. from gateway bot's _channel_name injection).
     */
    private function resolveChannelName(string $channelId, ?string $hint = null): string
    {
        if ($hint) {
            return $hint;
        }
        $flipped = array_flip($this->channelCache);
        return $flipped[$channelId] ?? $channelId;
    }

    /**
     * Make a JSON API call to Discord.
     */
    private function api(string $method, string $endpoint, ?array $json = null): array
    {
        $body = $json !== null ? json_encode($json) : null;
        $headers = ["Content-Type: application/json"];
        return $this->request($method, $endpoint, $body, $headers);
    }

    /**
     * Make a raw HTTP request to the Discord API.
     */
    private function request(string $method, string $endpoint, ?string $body = null, array $extraHeaders = []): array
    {
        $url = self::API_BASE . $endpoint;

        $headers = array_merge([
            "Authorization: Bot {$this->botToken}",
            "User-Agent: ChatBridge/1.0",
        ], $extraHeaders);

        $opts = [
            'http' => [
                'method'  => $method,
                'header'  => implode("\r\n", $headers),
                'timeout' => 30,
                'ignore_errors' => true,
            ],
        ];

        if ($body !== null) {
            $opts['http']['content'] = $body;
        }

        $ctx      = stream_context_create($opts);
        $response = file_get_contents($url, false, $ctx);

        if ($response === false) {
            throw new \RuntimeException("Discord API request failed: {$method} {$endpoint}");
        }

        // DELETE returns 204 No Content
        if ($response === '') {
            return [];
        }

        $decoded = json_decode($response, true);
        if (isset($decoded['code']) && isset($decoded['message'])) {
            throw new \RuntimeException("Discord API error: {$decoded['message']} (code {$decoded['code']})");
        }

        return $decoded ?? [];
    }

    private function truncate(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 3) . '...' : $text;
    }

    private function sanitizeChannelName(string $name): string
    {
        $name = strtolower($name);
        $name = preg_replace('/[^a-z0-9-]/', '-', $name);
        $name = preg_replace('/-+/', '-', $name);
        return trim($name, '-');
    }
}
