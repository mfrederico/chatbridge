<?php

namespace ChatBridge;

/**
 * Enforces tenant isolation by restricting channel mapping.
 *
 * A bridge instance only knows about its own tenant's channels.
 * Inbound messages from unmapped channels are silently rejected.
 */
class TenantScope
{
    private string $tenantId;
    private string $prefix;

    /** @var array<string, string> local → external channel map */
    private array $channelMap;

    /** @var array<string, string> external → local (reverse of channelMap) */
    private array $reverseMap;

    /**
     * @param string $tenantId   Tenant slug (e.g. "ltz", "dev")
     * @param array  $channelMap Optional explicit map: ['general' => 'ext-channel-id']
     *                           If empty, auto-generates "{tenantId}-{local}" pattern.
     */
    public function __construct(string $tenantId, array $channelMap = [])
    {
        $this->tenantId = $tenantId;
        $this->prefix = $tenantId;
        $this->channelMap = $channelMap;
        $this->reverseMap = array_flip($channelMap);
    }

    public function tenantId(): string
    {
        return $this->tenantId;
    }

    /**
     * Map a local channel name to the external channel.
     * Falls back to "{prefix}-{local}" naming convention.
     */
    public function externalChannel(string $local): string
    {
        return $this->channelMap[$local] ?? "{$this->prefix}-{$local}";
    }

    /**
     * Map an external channel back to a local channel name.
     * Returns null if this channel doesn't belong to this tenant — the key isolation check.
     */
    public function localChannel(string $external): ?string
    {
        // Check explicit map first
        if (isset($this->reverseMap[$external])) {
            return $this->reverseMap[$external];
        }

        // Check convention: "{prefix}-{local}"
        $expectedPrefix = $this->prefix . '-';
        if (str_starts_with($external, $expectedPrefix)) {
            return substr($external, strlen($expectedPrefix));
        }

        // Not ours — reject
        return null;
    }

    /**
     * Register a channel mapping at runtime.
     */
    public function mapChannel(string $local, string $external): void
    {
        $this->channelMap[$local] = $external;
        $this->reverseMap[$external] = $local;
    }
}
