<?php

declare(strict_types=1);

namespace Tests\Agent001\SyliusAiAssistantPlugin\Unit\MessageHandler;

use Agent001\SyliusAiAssistantPlugin\Channel\StoreChannels;
use Agent001\SyliusAiAssistantPlugin\Client\Agent001ClientInterface;
use Agent001\SyliusAiAssistantPlugin\Entity\Agent001Setting;
use Agent001\SyliusAiAssistantPlugin\Exception\CatalogSyncLockedException;
use Agent001\SyliusAiAssistantPlugin\Message\RefreshCatalogMessage;
use Agent001\SyliusAiAssistantPlugin\MessageHandler\RefreshCatalogMessageHandler;
use Agent001\SyliusAiAssistantPlugin\Reader\ProductReaderInterface;
use Agent001\SyliusAiAssistantPlugin\Reader\StoreContextReaderInterface;
use Agent001\SyliusAiAssistantPlugin\Repository\Agent001ConnectionRepository;
use Agent001\SyliusAiAssistantPlugin\Repository\Agent001SettingRepository;
use Agent001\SyliusAiAssistantPlugin\Sync\IndexingWatcher;
use Agent001\SyliusAiAssistantPlugin\Sync\Synchronizer;
use Agent001\SyliusAiAssistantPlugin\Sync\SyncScheduler;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sylius\Component\Channel\Repository\ChannelRepositoryInterface;
use Sylius\Component\Core\Model\Channel;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;

final class RefreshCatalogMessageHandlerTest extends TestCase
{
    private int $queued = 0;

    private Agent001Setting $setting;

    protected function setUp(): void
    {
        $this->queued = 0;
        $this->setting = new Agent001Setting('WEB');
        $this->setting->assignAgent('0198a6c2-1b3e-7c11-9d2a-3f4b5c6d7e8f', 'token', true, 'https://shop.test');
        $this->setting->setSetupCompleted(true);
    }

    public function testARunningSynchronizationKeepsTheRequestPendingAndFailsForARetry(): void
    {
        [$handler, $scheduler] = $this->handler(channelEnabled: true, claimed: false);
        $scheduler->requestFullSync();
        $scheduler->dispatchPending();
        $this->assertSame(1, $this->queued);

        try {
            $handler(new RefreshCatalogMessage('WEB'));
            $this->fail('The locked synchronization did not fail.');
        } catch (CatalogSyncLockedException $exception) {
            $this->assertStringContainsString('WEB', $exception->getMessage());
        }

        $scheduler->requestFullSync();
        $scheduler->dispatchPending();
        $this->assertSame(1, $this->queued);
    }

    public function testASynchronizationThatCannotStartReleasesTheRequestWithoutARetry(): void
    {
        [$handler, $scheduler] = $this->handler(channelEnabled: false, claimed: true);
        $scheduler->requestFullSync();
        $scheduler->dispatchPending();

        $handler(new RefreshCatalogMessage('WEB'));

        $this->assertSame(Agent001Setting::STATUS_FAILED, $this->setting->getSyncStatus());
        $scheduler->requestFullSync();
        $scheduler->dispatchPending();
        $this->assertSame(2, $this->queued);
    }

    /**
     * @return array{RefreshCatalogMessageHandler, SyncScheduler}
     */
    private function handler(bool $channelEnabled, bool $claimed): array
    {
        $connectionRepository = $this->createMock(Agent001ConnectionRepository::class);
        $connectionRepository->method('apiKey')->willReturn('api-key');

        $settingRepository = $this->createMock(Agent001SettingRepository::class);
        $settingRepository->method('findOneByChannelCode')->willReturn($this->setting);
        $settingRepository->method('findWithAgent')->willReturn([$this->setting]);
        $settingRepository->method('claimSync')->willReturn($claimed);

        $channel = new Channel();
        $channel->setCode('WEB');
        $channelRepository = $this->createMock(ChannelRepositoryInterface::class);
        $channelRepository->method('findBy')->willReturn($channelEnabled ? [$channel] : []);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            ++$this->queued;

            return Envelope::wrap($message);
        });

        $scheduler = new SyncScheduler(
            messageBus: $bus,
            settingRepository: $settingRepository,
            connectionRepository: $connectionRepository,
            cache: new ArrayAdapter(),
            logger: new NullLogger(),
        );
        $synchronizer = new Synchronizer(
            $this->createMock(ProductReaderInterface::class),
            $this->createMock(StoreContextReaderInterface::class),
            $this->createMock(Agent001ClientInterface::class),
            $connectionRepository,
            $settingRepository,
            new StoreChannels($channelRepository),
            $this->createMock(EntityManagerInterface::class),
            new ArrayAdapter(),
            new NullLogger(),
        );

        return [
            new RefreshCatalogMessageHandler(
                synchronizer: $synchronizer,
                scheduler: $scheduler,
                settingRepository: $settingRepository,
                indexingWatcher: new IndexingWatcher($bus, $this->createMock(SendersLocatorInterface::class)),
            ),
            $scheduler,
        ];
    }
}
