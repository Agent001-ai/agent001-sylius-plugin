<?php

declare(strict_types=1);

namespace Agent001\SyliusAiAssistantPlugin\Message;

final class RefreshCatalogMessage
{
    public function __construct(
        public readonly string $channelCode,
    ) {
    }
}
