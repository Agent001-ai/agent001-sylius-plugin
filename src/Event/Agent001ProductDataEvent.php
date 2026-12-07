<?php

declare(strict_types=1);

namespace Agent001\SyliusAiAssistantPlugin\Event;

use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\ProductVariantInterface;

final class Agent001ProductDataEvent
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        private array $data,
        private readonly ProductInterface|ProductVariantInterface $source,
        private readonly ChannelInterface $channel,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function setData(array $data): void
    {
        $this->data = $data;
    }

    public function getSource(): ProductInterface|ProductVariantInterface
    {
        return $this->source;
    }

    public function getChannel(): ChannelInterface
    {
        return $this->channel;
    }

    public function isVariant(): bool
    {
        return $this->source instanceof ProductVariantInterface;
    }
}
