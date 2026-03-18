<?php

namespace ChatBridge\Contracts;

/**
 * Every platform (Discord, Slack, Telegram, etc.) implements this.
 * Keep it minimal — just enough to relay messages and files.
 */
interface PlatformAdapter
{
    /**
     * Send a text message to an external channel.
     * Returns the external platform's message ID.
     */
    public function send(string $channel, string $text): string;

    /**
     * Upload a file/attachment to an external channel.
     * Returns the external platform's message or file ID.
     *
     * @param string $channel  External channel ID or name
     * @param string $filename Original filename
     * @param string $mime     MIME type
     * @param string $data     Raw file bytes
     * @param string $text     Optional caption/message text
     */
    public function sendFile(string $channel, string $filename, string $mime, string $data, string $text = ''): string;

    /**
     * Edit an existing message on the external platform.
     */
    public function edit(string $channel, string $externalMsgId, string $text): bool;

    /**
     * Delete a message on the external platform.
     */
    public function delete(string $channel, string $externalMsgId): bool;

    /**
     * Parse an inbound webhook payload into an InboundEvent, or null if not a message.
     */
    public function parse(array $headers, string $body): ?InboundEvent;

    /**
     * Verify that an inbound webhook is authentic.
     */
    public function verify(array $headers, string $body): bool;

    /**
     * Create a channel on the external platform. Returns external channel ID.
     */
    public function createChannel(string $name): string;
}
