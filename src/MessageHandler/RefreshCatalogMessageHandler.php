<?php

declare(strict_types=1);

namespace Agent001\SyliusAiAssistantPlugin\MessageHandler;

use Agent001\SyliusAiAssistantPlugin\DependencyInjection\Agent001SyliusAiAssistantExtension;
use Agent001\SyliusAiAssistantPlugin\Exception\CatalogSyncLockedException;
use Agent001\SyliusAiAssistantPlugin\Message\RefreshCatalogMessage;
use Agent001\SyliusAiAssistantPlugin\Repository\Agent001SettingRepository;
use Agent001\SyliusAiAssistantPlugin\Sync\IndexingWatcher;
use Agent001\SyliusAiAssistantPlugin\Sync\Synchronizer;
use Agent001\SyliusAiAssistantPlugin\Sync\SyncScheduler;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: Agent001SyliusAiAssistantExtension::COMMAND_BUS)]
final class RefreshCatalogMessageHandler
{
    public function __construct(
        private readonly Synchronizer $synchronizer,
        private readonly SyncScheduler $scheduler,
        private readonly Agent001SettingRepository $settingRepository,
        private readonly IndexingWatcher $indexingWatcher,
    ) {
    }

    public function __invoke(RefreshCatalogMessage $message): void
    {
        $this->scheduler->releaseFullSync(channelCode: $message->channelCode);

        $result = $this->synchronizer->sync($message->channelCode);
        if (Synchronizer::ALREADY_RUNNING === $result['message']) {
            $this->scheduler->holdFullSync(channelCode: $message->channelCode);

            throw CatalogSyncLockedException::forChannel(channelCode: $message->channelCode);
        }

        if (!$result['success']) {
            return;
        }

        $setting = $this->settingRepository->findOneByChannelCode($message->channelCode);
        if (null !== $setting) {
            $this->indexingWatcher->watch($setting);
        }
    }
}
