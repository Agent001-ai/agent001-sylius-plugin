<?php

declare(strict_types=1);

namespace Agent001\SyliusAiAssistantPlugin\Exception;

final class CatalogSyncLockedException extends \RuntimeException
{
    public static function forChannel(string $channelCode): self
    {
        return new self(message: sprintf('A full synchronization of channel %s is already running.', $channelCode));
    }
}
