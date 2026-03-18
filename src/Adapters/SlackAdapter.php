<?php

namespace ChatBridge\Adapters;

use ChatBridge\Contracts\InboundEvent;
use ChatBridge\Contracts\InboundFile;
use ChatBridge\Contracts\PlatformAdapter;

/**
 * Slack adapter using Bot Token + Events API.
 *
 * Setup:
 *   1. Create a Slack app at https://api.slack.com/apps
 *   2. Bot Token Scopes: chat:write, files:read, files:write, channels:read, channels:manage
 *   3. Subscribe to events: message.channels
 *   4. Set Event Subscriptions Request URL to your bridge webhook endpoint
 *   5. Install app to workspace
 */
class SlackAdapter implements PlatformAdapter
{
    private const API_BASE = 'https://slack.com/api';

    private string $botToken;
    private ?string $signingSecret;

    /** @var array<string, string> channel name → channel ID cache */
    private array $channelCache = [];

    public function __construct(string $botToken, ?string $signingSecret = null)
    {
        $this->botToken     = $botToken;
        $this->signingSecret = $signingSecret;
    }

    public function send(string $channel, string $text): string
    {
        $channelId = $this->resolveChannel($channel);
        $response  = $this->api('chat.postMessage', [
            'channel' => $channelId,
            'text'    => $text,
        ]);
        return $response['ts'];
    }

    public function sendFile(string $channel, string $filename, string $mime, string $data, string $text = ''): string
    {
        $channelId = $this->resolveChannel($channel);

        // Slack v2 file upload: get upload URL, upload, then complete
        $urlResponse = $this->api('files.getUploadURLExternal', [
            'filename' => $filename,
            'length'   => strlen($data),
        ]);

        // Upload to the presigned URL
        $uploadUrl = $urlResponse['upload_url'];
        $this->rawPost($uploadUrl, $data, $mime);

        // Complete the upload and share to channel
        $complete = $this->api('files.completeUploadExternal', [
            'files' => [['id' => $urlResponse['file_id'], 'title' => $filename]],
            'channel_id' => $channelId,
            'initial_comment' => $text,
        ]);

        // Return the file ID as the external message ID
        return $urlResponse['file_id'];
    }

    public function edit(string $channel, string $externalMsgId, string $text): bool
    {
        $channelId = $this->resolveChannel($channel);
        $this->api('chat.update', [
            'channel' => $channelId,
            'ts'      => $externalMsgId,
            'text'    => $text,
        ]);
        return true;
    }

    public function delete(string $channel, string $externalMsgId): bool
    {
        $channelId = $this->resolveChannel($channel);
        $this->api('chat.delete', [
            'channel' => $channelId,
            'ts'      => $externalMsgId,
        ]);
        return true;
    }

    public function parse(array $headers, string $body): ?InboundEvent
    {
        $payload = json_decode($body, true);
        if (!$payload) {
            return null;
        }

        // Slack URL verification challenge
        if (($payload['type'] ?? '') === 'url_verification') {
            return null; // host should respond with $payload['challenge']
        }

        $event = $payload['event'] ?? null;
        if (!$event) {
            return null;
        }

        // Skip bot messages
        if (!empty($event['bot_id']) || ($event['subtype'] ?? '') === 'bot_message') {
            return null;
        }

        $eventType = $event['type'] ?? '';
        $subtype   = $event['subtype'] ?? '';

        return match (true) {
            $eventType === 'message' && $subtype === ''              => $this->parseCreate($event),
            $eventType === 'message' && $subtype === 'message_changed' => $this->parseEdit($event),
            $eventType === 'message' && $subtype === 'message_deleted' => $this->parseDelete($event),
            default => null,
        };
    }

    public function verify(array $headers, string $body): bool
    {
        if (!$this->signingSecret) {
            return true;
        }

        $timestamp = $headers['X-Slack-Request-Timestamp'] ?? $headers['x-slack-request-timestamp'] ?? '';
        $signature = $headers['X-Slack-Signature'] ?? $headers['x-slack-signature'] ?? '';

        if (!$timestamp || !$signature) {
            return false;
        }

        // Reject requests older than 5 minutes
        if (abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $baseString = "v0:{$timestamp}:{$body}";
        $expected   = 'v0=' . hash_hmac('sha256', $baseString, $this->signingSecret);

        return hash_equals($expected, $signature);
    }

    public function createChannel(string $name): string
    {
        $response = $this->api('conversations.create', [
            'name' => $this->sanitizeChannelName($name),
        ]);
        $id = $response['channel']['id'];
        $this->channelCache[$name] = $id;
        return $id;
    }

    /**
     * Download a file from Slack (requires bot token auth).
     */
    public function downloadFile(string $url): array
    {
        $ctx = stream_context_create(['http' => [
            'header'  => "Authorization: Bearer {$this->botToken}\r\nUser-Agent: ChatBridge/1.0\r\n",
            'timeout' => 30,
        ]]);

        $data = file_get_contents($url, false, $ctx);
        if ($data === false) {
            throw new \RuntimeException("Failed to download Slack file: {$url}");
        }

        $filename = basename(parse_url($url, PHP_URL_PATH));
        return ['data' => $data, 'mime' => 'application/octet-stream', 'filename' => $filename];
    }

    /**
     * Load and cache all channels from the workspace.
     */
    public function loadChannels(): array
    {
        $response = $this->api('conversations.list', ['types' => 'public_channel', 'limit' => 1000]);
        $this->channelCache = [];
        foreach ($response['channels'] ?? [] as $ch) {
            $this->channelCache[$ch['name']] = $ch['id'];
        }
        return $this->channelCache;
    }

    public function mapChannel(string $name, string $id): void
    {
        $this->channelCache[$name] = $id;
    }

    /**
     * Handle Slack's URL verification challenge.
     * Call this from your webhook endpoint: if non-null, echo it and return.
     */
    public function getChallenge(string $body): ?string
    {
        $payload = json_decode($body, true);
        if (($payload['type'] ?? '') === 'url_verification') {
            return $payload['challenge'] ?? null;
        }
        return null;
    }

    // ── Internals ───────────────────────────────────────────────

    private function parseCreate(array $event): InboundEvent
    {
        $files = [];
        foreach ($event['files'] ?? [] as $f) {
            $files[] = new InboundFile(
                url: $f['url_private'] ?? '',
                filename: $f['name'] ?? 'file',
                mime: $f['mimetype'] ?? 'application/octet-stream',
                size: $f['size'] ?? 0,
            );
        }

        $channelName = $this->resolveChannelName($event['channel']);

        return new InboundEvent(
            type: InboundEvent::TYPE_CREATE,
            id: $event['ts'],
            channel: $channelName,
            author: $event['user'] ?? 'Unknown',
            authorId: $event['user'] ?? '',
            text: $event['text'] ?? '',
            files: $files,
        );
    }

    private function parseEdit(array $event): ?InboundEvent
    {
        $msg = $event['message'] ?? [];
        if (empty($msg['ts'])) {
            return null;
        }

        $channelName = $this->resolveChannelName($event['channel']);

        return new InboundEvent(
            type: InboundEvent::TYPE_EDIT,
            id: $msg['ts'],
            channel: $channelName,
            author: $msg['user'] ?? '',
            authorId: $msg['user'] ?? '',
            text: $msg['text'] ?? '',
        );
    }

    private function parseDelete(array $event): ?InboundEvent
    {
        $ts = $event['previous_message']['ts'] ?? $event['deleted_ts'] ?? null;
        if (!$ts) {
            return null;
        }

        $channelName = $this->resolveChannelName($event['channel']);

        return new InboundEvent(
            type: InboundEvent::TYPE_DELETE,
            id: $ts,
            channel: $channelName,
            author: '',
            authorId: '',
            text: '',
        );
    }

    private function resolveChannel(string $channel): string
    {
        // Already a Slack channel ID (starts with C)
        if (preg_match('/^C[A-Z0-9]+$/', $channel)) {
            return $channel;
        }

        if (isset($this->channelCache[$channel])) {
            return $this->channelCache[$channel];
        }

        if (empty($this->channelCache)) {
            $this->loadChannels();
            if (isset($this->channelCache[$channel])) {
                return $this->channelCache[$channel];
            }
        }

        throw new \RuntimeException("Cannot resolve Slack channel: {$channel}");
    }

    private function resolveChannelName(string $channelId): string
    {
        $flipped = array_flip($this->channelCache);
        return $flipped[$channelId] ?? $channelId;
    }

    private function api(string $method, array $params = []): array
    {
        $url  = self::API_BASE . '/' . $method;
        $json = json_encode($params);

        $ctx = stream_context_create(['http' => [
            'method'  => 'POST',
            'header'  => implode("\r\n", [
                "Authorization: Bearer {$this->botToken}",
                "Content-Type: application/json; charset=utf-8",
                "User-Agent: ChatBridge/1.0",
            ]),
            'content' => $json,
            'timeout' => 30,
            'ignore_errors' => true,
        ]]);

        $response = file_get_contents($url, false, $ctx);
        if ($response === false) {
            throw new \RuntimeException("Slack API request failed: {$method}");
        }

        $decoded = json_decode($response, true);
        if (!($decoded['ok'] ?? false)) {
            $error = $decoded['error'] ?? 'unknown_error';
            throw new \RuntimeException("Slack API error: {$error}");
        }

        return $decoded;
    }

    private function rawPost(string $url, string $data, string $contentType): void
    {
        $ctx = stream_context_create(['http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: {$contentType}\r\nUser-Agent: ChatBridge/1.0\r\n",
            'content' => $data,
            'timeout' => 30,
        ]]);
        file_get_contents($url, false, $ctx);
    }

    private function sanitizeChannelName(string $name): string
    {
        $name = strtolower($name);
        $name = preg_replace('/[^a-z0-9-]/', '-', $name);
        $name = preg_replace('/-+/', '-', $name);
        return substr(trim($name, '-'), 0, 80); // Slack limit
    }
}
