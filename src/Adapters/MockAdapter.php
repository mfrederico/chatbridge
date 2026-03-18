<?php

namespace ChatBridge\Adapters;

use ChatBridge\Contracts\InboundEvent;
use ChatBridge\Contracts\InboundFile;
use ChatBridge\Contracts\PlatformAdapter;

/**
 * Mock adapter for testing. Stores messages in a SQLite DB so the test
 * UI can display them as a fake "external platform".
 */
class MockAdapter implements PlatformAdapter
{
    private \PDO $db;
    private int $nextId = 1;

    public function __construct(string $sqlitePath)
    {
        $dir = dirname($sqlitePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $this->db = new \PDO("sqlite:{$sqlitePath}", null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);

        $this->db->exec("
            CREATE TABLE IF NOT EXISTS mock_messages (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                channel     TEXT NOT NULL,
                author      TEXT NOT NULL DEFAULT 'System',
                content     TEXT NOT NULL DEFAULT '',
                filename    TEXT DEFAULT NULL,
                mime        TEXT DEFAULT NULL,
                file_b64    TEXT DEFAULT NULL,
                is_deleted  INTEGER NOT NULL DEFAULT 0,
                created_at  TEXT NOT NULL DEFAULT (datetime('now'))
            )
        ");
    }

    public function send(string $channel, string $text): string
    {
        $stmt = $this->db->prepare(
            "INSERT INTO mock_messages (channel, author, content) VALUES (?, 'Bridge', ?)"
        );
        $stmt->execute([$channel, $text]);
        return (string) $this->db->lastInsertId();
    }

    public function sendFile(string $channel, string $filename, string $mime, string $data, string $text = ''): string
    {
        $stmt = $this->db->prepare(
            "INSERT INTO mock_messages (channel, author, content, filename, mime, file_b64) VALUES (?, 'Bridge', ?, ?, ?, ?)"
        );
        $stmt->execute([$channel, $text, $filename, $mime, base64_encode($data)]);
        return (string) $this->db->lastInsertId();
    }

    public function edit(string $channel, string $externalMsgId, string $text): bool
    {
        $stmt = $this->db->prepare("UPDATE mock_messages SET content = ? WHERE id = ?");
        $stmt->execute([$text, $externalMsgId]);
        return true;
    }

    public function delete(string $channel, string $externalMsgId): bool
    {
        $stmt = $this->db->prepare("UPDATE mock_messages SET is_deleted = 1 WHERE id = ?");
        $stmt->execute([$externalMsgId]);
        return true;
    }

    public function parse(array $headers, string $body): ?InboundEvent
    {
        $data = json_decode($body, true);
        if (!$data || empty($data['channel']) || empty($data['content'])) {
            return null;
        }

        $files = [];
        if (!empty($data['filename']) && !empty($data['file_b64'])) {
            $files[] = new InboundFile(
                url: 'mock://' . $data['filename'],
                filename: $data['filename'],
                mime: $data['mime'] ?? 'application/octet-stream',
                size: strlen(base64_decode($data['file_b64'])),
            );
        }

        $type = $data['type'] ?? InboundEvent::TYPE_CREATE;

        return new InboundEvent(
            type: $type,
            id: $data['id'] ?? ('mock-' . uniqid()),
            channel: $data['channel'],
            author: $data['author'] ?? 'External User',
            authorId: $data['author_id'] ?? 'ext-1',
            text: $data['content'],
            files: $files,
        );
    }

    public function verify(array $headers, string $body): bool
    {
        return true;
    }

    public function createChannel(string $name): string
    {
        return 'mock-channel-' . $name;
    }

    /**
     * Get all messages for a channel (for the test UI to display).
     */
    public function getMessages(string $channel, int $afterId = 0): array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM mock_messages WHERE channel = ? AND id > ? AND is_deleted = 0 ORDER BY id ASC"
        );
        $stmt->execute([$channel, $afterId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Get all channels that have messages.
     */
    public function getChannels(): array
    {
        $stmt = $this->db->query(
            "SELECT DISTINCT channel FROM mock_messages WHERE is_deleted = 0 ORDER BY channel"
        );
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }
}
