<?php

declare(strict_types=1);

namespace ZanHosting\ZanWebSocket\_dto;

/** @internal */
final readonly class ZanWebSocketFrame
{
    public function __construct(
        public bool $isFinal = false,
        public int $opcode = 0,
        public string $payload = '',
        public string $errorMessage = '',
    ) {}

    public function isError(): bool
    {
        return $this->errorMessage !== '';
    }
}
