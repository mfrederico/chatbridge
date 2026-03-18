<?php

namespace ChatBridge\Contracts;

/**
 * Represents a message received from an external platform.
 */
class InboundEvent
{
    public const TYPE_CREATE = 'create';
    public const TYPE_EDIT   = 'edit';
    public const TYPE_DELETE = 'delete';

    public function __construct(
        public readonly string $type,
        public readonly string $id,
        public readonly string $channel,
        public readonly string $author,
        public readonly string $authorId,
        public readonly string $text,
        /** @var InboundFile[] */
        public readonly array  $files = [],
    ) {}
}
