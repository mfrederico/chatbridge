<?php

namespace ChatBridge;

use PDO;

/**
 * Dedup log backed by SQLite. Tracks which local messages map to which
 * external messages so we never echo or double-post.
 *
 * One file per tenant keeps isolation physical, not just logical.
 */
class SyncMap
{
    private PDO $db;

    public function __construct(string $sqlitePath)
    {
        $dir = dirname($sqlitePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $this->db = new PDO("sqlite:{$sqlitePath}", null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $this->db->exec("
            CREATE TABLE IF NOT EXISTS sync_map (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                local_id    TEXT,
                external_id TEXT NOT NULL,
                channel     TEXT NOT NULL DEFAULT '',
                direction   TEXT NOT NULL DEFAULT 'out',
                created_at  TEXT NOT NULL DEFAULT (datetime('now'))
            );
            CREATE UNIQUE INDEX IF NOT EXISTS idx_ext ON sync_map(external_id);
            CREATE INDEX IF NOT EXISTS idx_local ON sync_map(local_id);
        ");
    }

    /**
     * Record a link between a local and external message.
     */
    public function link(?string $localId, string $externalId, string $channel, string $direction = 'out'): void
    {
        $stmt = $this->db->prepare(
            "INSERT OR IGNORE INTO sync_map (local_id, external_id, channel, direction) VALUES (?, ?, ?, ?)"
        );
        $stmt->execute([$localId, $externalId, $channel, $direction]);
    }

    /**
     * Has this local message already been relayed out?
     */
    public function hasLocal(string $localId): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM sync_map WHERE local_id = ? LIMIT 1");
        $stmt->execute([$localId]);
        return (bool) $stmt->fetch();
    }

    /**
     * Has this external message already been relayed in?
     */
    public function hasExternal(string $externalId): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM sync_map WHERE external_id = ? LIMIT 1");
        $stmt->execute([$externalId]);
        return (bool) $stmt->fetch();
    }

    /**
     * Find the external ID for a local message (for edit/delete sync).
     */
    public function getExternalId(string $localId): ?string
    {
        $stmt = $this->db->prepare("SELECT external_id FROM sync_map WHERE local_id = ? LIMIT 1");
        $stmt->execute([$localId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $row['external_id'] : null;
    }

    /**
     * Find the local ID for an external message (for inbound edit/delete).
     */
    public function getLocalId(string $externalId): ?string
    {
        $stmt = $this->db->prepare("SELECT local_id FROM sync_map WHERE external_id = ? LIMIT 1");
        $stmt->execute([$externalId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $row['local_id'] : null;
    }

    /**
     * Remove a mapping (when a message is deleted on both sides).
     */
    public function unlink(string $externalId): void
    {
        $stmt = $this->db->prepare("DELETE FROM sync_map WHERE external_id = ?");
        $stmt->execute([$externalId]);
    }
}
