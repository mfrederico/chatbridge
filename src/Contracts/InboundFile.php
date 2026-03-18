<?php

namespace ChatBridge\Contracts;

/**
 * A file/attachment received from an external platform.
 */
class InboundFile
{
    public function __construct(
        public readonly string $url,
        public readonly string $filename,
        public readonly string $mime,
        public readonly int    $size,
    ) {}
}
