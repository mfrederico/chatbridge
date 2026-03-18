<?php

namespace ChatBridge;

use ChatBridge\Contracts\InboundEvent;
use ChatBridge\Contracts\InboundFile;
use ChatBridge\Contracts\PlatformAdapter;

/**
 * The entire bridge in one class. Relays messages and files between
 * a local app and an external platform, with dedup and tenant isolation.
 *
 * Usage:
 *   $bridge = new Bridge('ltz', new DiscordAdapter($token), '/cache/bridges/ltz.sqlite');
 *   $bridge->relay('general', '42', 'Hello!', 'Mike');                  // local → external
 *   $msg = $bridge->receive($headers, $body);                          // external → local
 *   $bridge->relayFile('general', '42', 'photo.jpg', 'image/jpeg', $bytes, 'Check this');
 */
class Bridge
{
    private TenantScope $scope;
    private PlatformAdapter $adapter;
    private SyncMap $map;

    /**
     * @param string          $tenantId    Tenant slug
     * @param PlatformAdapter $adapter     Platform adapter (Discord, Slack, etc.)
     * @param string          $syncDbPath  Path to SQLite sync map file (one per tenant)
     * @param array           $channelMap  Optional explicit channel mapping
     */
    public function __construct(
        string $tenantId,
        PlatformAdapter $adapter,
        string $syncDbPath,
        array $channelMap = []
    ) {
        $this->scope   = new TenantScope($tenantId, $channelMap);
        $this->adapter = $adapter;
        $this->map     = new SyncMap($syncDbPath);
    }

    // ── Outbound: Local → External ──────────────────────────────

    /**
     * Relay a text message to the external platform.
     */
    public function relay(string $channel, string $localId, string $text, string $author): ?string
    {
        if ($this->map->hasLocal($localId)) {
            return null;
        }

        $extChannel = $this->scope->externalChannel($channel);
        $formatted  = "**{$author}**: {$text}";
        $extId      = $this->adapter->send($extChannel, $formatted);

        $this->map->link($localId, $extId, $channel, 'out');

        return $extId;
    }

    /**
     * Relay a file/attachment to the external platform.
     */
    public function relayFile(
        string $channel,
        string $localId,
        string $filename,
        string $mime,
        string $data,
        string $caption = ''
    ): ?string {
        // Use a composite key so the same message can have text + file
        $fileKey = "{$localId}:file:{$filename}";
        if ($this->map->hasLocal($fileKey)) {
            return null;
        }

        $extChannel = $this->scope->externalChannel($channel);
        $extId      = $this->adapter->sendFile($extChannel, $filename, $mime, $data, $caption);

        $this->map->link($fileKey, $extId, $channel, 'out');

        return $extId;
    }

    /**
     * Relay an edit to the external platform.
     */
    public function relayEdit(string $channel, string $localId, string $text, string $author): bool
    {
        $extId = $this->map->getExternalId($localId);
        if (!$extId) {
            return false;
        }

        $extChannel = $this->scope->externalChannel($channel);
        return $this->adapter->edit($extChannel, $extId, "**{$author}**: {$text}");
    }

    /**
     * Relay a delete to the external platform.
     */
    public function relayDelete(string $channel, string $localId): bool
    {
        $extId = $this->map->getExternalId($localId);
        if (!$extId) {
            return false;
        }

        $extChannel = $this->scope->externalChannel($channel);
        $result = $this->adapter->delete($extChannel, $extId);

        if ($result) {
            $this->map->unlink($extId);
        }

        return $result;
    }

    // ── Inbound: External → Local ───────────────────────────────

    /**
     * Process an inbound webhook from the external platform.
     *
     * Returns an array the host app can act on, or null if the message
     * should be ignored (echo, wrong tenant, invalid, etc.).
     *
     * Return shape for TYPE_CREATE:
     *   ['type' => 'create', 'channel' => 'general', 'author' => 'Mike',
     *    'author_id' => '12345', 'text' => 'Hello', 'files' => [InboundFile, ...],
     *    'external_id' => '...']
     *
     * Return shape for TYPE_EDIT:
     *   ['type' => 'edit', 'local_id' => '42', 'text' => 'Updated', ...]
     *
     * Return shape for TYPE_DELETE:
     *   ['type' => 'delete', 'local_id' => '42']
     */
    public function receive(array $headers, string $body): ?array
    {
        if (!$this->adapter->verify($headers, $body)) {
            return null;
        }

        $event = $this->adapter->parse($headers, $body);
        if (!$event) {
            return null;
        }

        // Tenant isolation: reject messages from channels we don't own
        $localChannel = $this->scope->localChannel($event->channel);
        if ($localChannel === null) {
            return null;
        }

        // Handle by event type
        return match ($event->type) {
            InboundEvent::TYPE_CREATE => $this->receiveCreate($event, $localChannel),
            InboundEvent::TYPE_EDIT   => $this->receiveEdit($event, $localChannel),
            InboundEvent::TYPE_DELETE => $this->receiveDelete($event),
            default => null,
        };
    }

    private function receiveCreate(InboundEvent $event, string $localChannel): ?array
    {
        // Echo check
        if ($this->map->hasExternal($event->id)) {
            return null;
        }

        // Record it so outbound relay won't echo it back
        $this->map->link(null, $event->id, $localChannel, 'in');

        return [
            'type'        => 'create',
            'channel'     => $localChannel,
            'author'      => $event->author,
            'author_id'   => $event->authorId,
            'text'        => $event->text,
            'files'       => $event->files,
            'external_id' => $event->id,
        ];
    }

    private function receiveEdit(InboundEvent $event, string $localChannel): ?array
    {
        $localId = $this->map->getLocalId($event->id);
        if (!$localId) {
            return null;
        }

        return [
            'type'     => 'edit',
            'channel'  => $localChannel,
            'local_id' => $localId,
            'text'     => $event->text,
        ];
    }

    private function receiveDelete(InboundEvent $event): ?array
    {
        $localId = $this->map->getLocalId($event->id);
        if (!$localId) {
            return null;
        }

        $this->map->unlink($event->id);

        return [
            'type'     => 'delete',
            'local_id' => $localId,
        ];
    }

    // ── Helpers ─────────────────────────────────────────────────

    /**
     * Get the tenant scope (for channel mapping management).
     */
    public function scope(): TenantScope
    {
        return $this->scope;
    }

    /**
     * Get the underlying adapter (for direct platform operations like createChannel).
     */
    public function adapter(): PlatformAdapter
    {
        return $this->adapter;
    }

    /**
     * Update the local_id for an inbound message after the host app stores it.
     * Call this so edit/delete sync works for inbound messages too.
     */
    public function confirmReceived(string $externalId, string $localId): void
    {
        // Update the sync map row that has null local_id
        $this->map->link($localId, $externalId, '', 'in');
    }
}
