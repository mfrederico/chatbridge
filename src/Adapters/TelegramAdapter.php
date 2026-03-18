<?php

namespace ChatBridge\Adapters;

use ChatBridge\Contracts\InboundEvent;
use ChatBridge\Contracts\InboundFile;
use ChatBridge\Contracts\PlatformAdapter;

/**
 * Telegram adapter using Bot API.
 *
 * Setup:
 *   1. Create a bot via @BotFather
 *   2. Set webhook: https://api.telegram.org/bot{TOKEN}/setWebhook?url={YOUR_URL}
 *   3. Add bot to groups/channels
 *
 * Telegram uses chat IDs (numeric) instead of channel names.
 * Map them via mapChannel('general', '-100123456789').
 */
class TelegramAdapter implements PlatformAdapter
{
    private const API_BASE = 'https://api.telegram.org/bot';

    private string $botToken;
    private ?string $secretToken;

    /** @var array<string, string> channel name → chat ID */
    private array $channelCache = [];

    /** @var string|null Bot's own user ID (to filter echo) */
    private ?string $botUserId = null;

    /**
     * @param string      $botToken    Telegram bot token from BotFather
     * @param string|null $secretToken Secret token for webhook verification (set via setWebhook)
     */
    public function __construct(string $botToken, ?string $secretToken = null)
    {
        $this->botToken    = $botToken;
        $this->secretToken = $secretToken;
    }

    public function send(string $channel, string $text): string
    {
        $chatId   = $this->resolveChannel($channel);
        $response = $this->api('sendMessage', [
            'chat_id'    => $chatId,
            'text'       => $text,
            'parse_mode' => 'Markdown',
        ]);
        return (string) $response['result']['message_id'];
    }

    public function sendFile(string $channel, string $filename, string $mime, string $data, string $text = ''): string
    {
        $chatId = $this->resolveChannel($channel);

        // Choose method based on mime type
        $method = 'sendDocument';
        $field  = 'document';
        if (str_starts_with($mime, 'image/')) {
            $method = 'sendPhoto';
            $field  = 'photo';
        } elseif (str_starts_with($mime, 'video/')) {
            $method = 'sendVideo';
            $field  = 'video';
        } elseif (str_starts_with($mime, 'audio/')) {
            $method = 'sendAudio';
            $field  = 'audio';
        }

        // Multipart upload
        $boundary = bin2hex(random_bytes(16));
        $body = '';

        // chat_id
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"chat_id\"\r\n\r\n{$chatId}\r\n";

        // caption
        if ($text !== '') {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"caption\"\r\n\r\n{$text}\r\n";
        }

        // file
        $body .= "--{$boundary}\r\n";
        $body .= "Content-Disposition: form-data; name=\"{$field}\"; filename=\"{$filename}\"\r\n";
        $body .= "Content-Type: {$mime}\r\n\r\n";
        $body .= $data . "\r\n";
        $body .= "--{$boundary}--\r\n";

        $url = self::API_BASE . $this->botToken . '/' . $method;
        $ctx = stream_context_create(['http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: multipart/form-data; boundary={$boundary}\r\nUser-Agent: ChatBridge/1.0\r\n",
            'content' => $body,
            'timeout' => 60,
            'ignore_errors' => true,
        ]]);

        $response = file_get_contents($url, false, $ctx);
        $decoded  = json_decode($response, true);

        if (!($decoded['ok'] ?? false)) {
            throw new \RuntimeException("Telegram API error: " . ($decoded['description'] ?? 'unknown'));
        }

        return (string) $decoded['result']['message_id'];
    }

    public function edit(string $channel, string $externalMsgId, string $text): bool
    {
        $chatId = $this->resolveChannel($channel);
        $this->api('editMessageText', [
            'chat_id'    => $chatId,
            'message_id' => (int) $externalMsgId,
            'text'       => $text,
            'parse_mode' => 'Markdown',
        ]);
        return true;
    }

    public function delete(string $channel, string $externalMsgId): bool
    {
        $chatId = $this->resolveChannel($channel);
        $this->api('deleteMessage', [
            'chat_id'    => $chatId,
            'message_id' => (int) $externalMsgId,
        ]);
        return true;
    }

    public function parse(array $headers, string $body): ?InboundEvent
    {
        $update = json_decode($body, true);
        if (!$update) {
            return null;
        }

        // Edited message
        if (isset($update['edited_message'])) {
            return $this->parseMessage($update['edited_message'], InboundEvent::TYPE_EDIT);
        }

        // New message
        if (isset($update['message'])) {
            return $this->parseMessage($update['message'], InboundEvent::TYPE_CREATE);
        }

        return null;
    }

    public function verify(array $headers, string $body): bool
    {
        if (!$this->secretToken) {
            return true;
        }

        $token = $headers['X-Telegram-Bot-Api-Secret-Token']
              ?? $headers['x-telegram-bot-api-secret-token']
              ?? '';

        return hash_equals($this->secretToken, $token);
    }

    public function createChannel(string $name): string
    {
        // Telegram doesn't support programmatic group creation via Bot API.
        // Groups must be created manually and the bot added to them.
        throw new \RuntimeException(
            'Telegram does not support bot-created channels. Create the group manually and use mapChannel().'
        );
    }

    /**
     * Download a file from Telegram servers.
     */
    public function downloadFile(string $fileId): array
    {
        $info = $this->api('getFile', ['file_id' => $fileId]);
        $path = $info['result']['file_path'];
        $url  = "https://api.telegram.org/file/bot{$this->botToken}/{$path}";

        $data = file_get_contents($url);
        if ($data === false) {
            throw new \RuntimeException("Failed to download Telegram file: {$fileId}");
        }

        $filename = basename($path);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $mimeMap = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'gif' => 'image/gif', 'webp' => 'image/webp', 'mp4' => 'video/mp4',
            'pdf' => 'application/pdf', 'zip' => 'application/zip',
        ];

        return [
            'data'     => $data,
            'mime'     => $mimeMap[$ext] ?? 'application/octet-stream',
            'filename' => $filename,
        ];
    }

    /**
     * Map a logical channel name to a Telegram chat ID.
     */
    public function mapChannel(string $name, string $chatId): void
    {
        $this->channelCache[$name] = $chatId;
    }

    /**
     * Set the bot's own user ID (used to filter self-messages).
     * Call getMe() once at setup and pass the ID here.
     */
    public function setBotUserId(string $id): void
    {
        $this->botUserId = $id;
    }

    // ── Internals ───────────────────────────────────────────────

    private function parseMessage(array $msg, string $type): ?InboundEvent
    {
        $from = $msg['from'] ?? [];

        // Skip our own messages
        if ($this->botUserId && ($from['id'] ?? '') == $this->botUserId) {
            return null;
        }
        if (!empty($from['is_bot'])) {
            return null;
        }

        $chatId   = (string) ($msg['chat']['id'] ?? '');
        $channel  = $this->resolveChannelName($chatId);
        $authorName = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? ''));

        // Collect files from various Telegram attachment types
        $files = [];
        if (!empty($msg['photo'])) {
            // Telegram sends multiple sizes; take the largest
            $photo = end($msg['photo']);
            $files[] = new InboundFile(
                url: $photo['file_id'],  // Telegram uses file_id, not URL
                filename: 'photo.jpg',
                mime: 'image/jpeg',
                size: $photo['file_size'] ?? 0,
            );
        }
        if (!empty($msg['document'])) {
            $doc = $msg['document'];
            $files[] = new InboundFile(
                url: $doc['file_id'],
                filename: $doc['file_name'] ?? 'document',
                mime: $doc['mime_type'] ?? 'application/octet-stream',
                size: $doc['file_size'] ?? 0,
            );
        }
        if (!empty($msg['video'])) {
            $vid = $msg['video'];
            $files[] = new InboundFile(
                url: $vid['file_id'],
                filename: $vid['file_name'] ?? 'video.mp4',
                mime: $vid['mime_type'] ?? 'video/mp4',
                size: $vid['file_size'] ?? 0,
            );
        }
        if (!empty($msg['audio'])) {
            $aud = $msg['audio'];
            $files[] = new InboundFile(
                url: $aud['file_id'],
                filename: $aud['file_name'] ?? 'audio',
                mime: $aud['mime_type'] ?? 'audio/mpeg',
                size: $aud['file_size'] ?? 0,
            );
        }

        return new InboundEvent(
            type: $type,
            id: (string) $msg['message_id'],
            channel: $channel,
            author: $authorName ?: 'Unknown',
            authorId: (string) ($from['id'] ?? ''),
            text: $msg['text'] ?? $msg['caption'] ?? '',
            files: $files,
        );
    }

    private function resolveChannel(string $channel): string
    {
        // Numeric chat ID
        if (is_numeric($channel)) {
            return $channel;
        }

        if (isset($this->channelCache[$channel])) {
            return $this->channelCache[$channel];
        }

        throw new \RuntimeException("Cannot resolve Telegram channel: {$channel}. Use mapChannel() first.");
    }

    private function resolveChannelName(string $chatId): string
    {
        $flipped = array_flip($this->channelCache);
        return $flipped[$chatId] ?? $chatId;
    }

    private function api(string $method, array $params = []): array
    {
        $url = self::API_BASE . $this->botToken . '/' . $method;

        $ctx = stream_context_create(['http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/json\r\nUser-Agent: ChatBridge/1.0\r\n",
            'content' => json_encode($params),
            'timeout' => 30,
            'ignore_errors' => true,
        ]]);

        $response = file_get_contents($url, false, $ctx);
        if ($response === false) {
            throw new \RuntimeException("Telegram API request failed: {$method}");
        }

        $decoded = json_decode($response, true);
        if (!($decoded['ok'] ?? false)) {
            throw new \RuntimeException("Telegram API error: " . ($decoded['description'] ?? 'unknown'));
        }

        return $decoded;
    }
}
