<?php

declare(strict_types=1);

namespace Tests\Agent001\SyliusAiAssistantPlugin\Unit\Sync;

use Agent001\SyliusAiAssistantPlugin\Entity\Agent001Setting;
use Agent001\SyliusAiAssistantPlugin\Message\RefreshCatalogMessage;
use Agent001\SyliusAiAssistantPlugin\Message\SyncProductMessage;
use Agent001\SyliusAiAssistantPlugin\Repository\Agent001ConnectionRepository;
use Agent001\SyliusAiAssistantPlugin\Repository\Agent001SettingRepository;
use Agent001\SyliusAiAssistantPlugin\Sync\SyncScheduler;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

final class SyncSchedulerTest extends TestCase
{
    /** @var list<Envelope> */
    private array $dispatched = [];

    private ?\Throwable $failure = null;

    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->dispatched = [];
        $this->failure = null;
        $this->cache = new ArrayAdapter();
    }

    public function testNothingIsDispatchedBeforeTheEndOfTheRequest(): void
    {
        $scheduler = $this->scheduler();
        $scheduler->queueProduct(productId: 5);
        $scheduler->requestFullSync();

        $this->assertSame([], $this->dispatched);
    }

    public function testProductsAreDispatchedOnceAndADeletionWinsOverAnUpsert(): void
    {
        $scheduler = $this->scheduler();
        $scheduler->queueProduct(productId: 5);
        $scheduler->queueProduct(productId: 5);
        $scheduler->queueProduct(productId: 6);
        $scheduler->queueProduct(productId: 6, operation: SyncProductMessage::OP_DELETE);
        $scheduler->queueProduct(productId: 6);
        $scheduler->queueProduct(productId: 0);

        $scheduler->dispatchPending();
        $scheduler->dispatchPending();

        $this->assertEquals([
            new SyncProductMessage(5),
            new SyncProductMessage(6, SyncProductMessage::OP_DELETE),
        ], $this->messages());
    }

    public function testAFullSyncIsQueuedWithADelayOncePerChannelWithACompletedSetup(): void
    {
        $scheduler = $this->scheduler(settings: [
            $this->setting('WEB'),
            $this->setting('B2B'),
            $this->setting('NEW', setupCompleted: false),
        ]);

        $scheduler->requestFullSync();
        $scheduler->dispatchPending();

        $this->assertEquals([new RefreshCatalogMessage('WEB'), new RefreshCatalogMessage('B2B')], $this->messages());
        $delay = $this->dispatched[0]->last(DelayStamp::class);
        $this->assertInstanceOf(DelayStamp::class, $delay);
        $this->assertSame(SyncScheduler::FULL_SYNC_DELAY_SECONDS * 1000, $delay->getDelay());
    }

    public function testAFullSyncWaitingInTheQueueIsNotQueuedAgainUntilItIsReleased(): void
    {
        $scheduler = $this->scheduler();

        $scheduler->requestFullSync();
        $scheduler->dispatchPending();
        $scheduler->requestFullSync();
        $scheduler->dispatchPending();
        $this->assertCount(1, $this->dispatched);

        $scheduler->releaseFullSync(channelCode: 'WEB');
        $scheduler->requestFullSync();
        $scheduler->dispatchPending();
        $this->assertCount(2, $this->dispatched);

        $scheduler->holdFullSync(channelCode: 'WEB');
        $scheduler->requestFullSync();
        $scheduler->dispatchPending();
        $this->assertCount(2, $this->dispatched);
    }

    public function testThePendingFullSyncOutlivesTheWholeRetrySchedule(): void
    {
        $retries = 0;
        for ($attempt = 0, $delay = 30; $attempt < 5; ++$attempt, $delay *= 2) {
            $retries += min($delay, 3600);
        }

        $this->assertGreaterThan(
            SyncScheduler::FULL_SYNC_DELAY_SECONDS + $retries,
            SyncScheduler::FULL_SYNC_PENDING_TTL_SECONDS,
        );
    }

    public function testAFullSyncThatCouldNotBeQueuedIsQueuedByTheNextRequest(): void
    {
        $scheduler = $this->scheduler();
        $this->failure = new TransportException('Database is gone.');

        $scheduler->requestFullSync();
        $scheduler->dispatchPending();
        $this->assertSame([], $this->dispatched);

        $this->failure = null;
        $scheduler->requestFullSync();
        $scheduler->dispatchPending();
        $this->assertEquals([new RefreshCatalogMessage('WEB')], $this->messages());
    }

    public function testAnUnexpectedDispatchErrorReleasesThePendingFullSyncAndIsRethrown(): void
    {
        $scheduler = $this->scheduler();
        $this->failure = new \LogicException('Broken serializer.');
        $scheduler->requestFullSync();

        try {
            $scheduler->dispatchPending();
            $this->fail('The exception was swallowed.');
        } catch (\LogicException) {
        }

        $this->failure = null;
        $scheduler->requestFullSync();
        $scheduler->dispatchPending();
        $this->assertEquals([new RefreshCatalogMessage('WEB')], $this->messages());
    }

    public function testAMassChangeQueuesAFullSyncInsteadOfProductUpsertsButKeepsDeletions(): void
    {
        $scheduler = $this->scheduler();
        for ($productId = 1; $productId <= SyncScheduler::MASS_CHANGE_THRESHOLD + 1; ++$productId) {
            $scheduler->queueProduct(productId: $productId);
        }
        $scheduler->queueProduct(productId: 500, operation: SyncProductMessage::OP_DELETE);

        $scheduler->dispatchPending();

        $this->assertEquals([
            new RefreshCatalogMessage('WEB'),
            new SyncProductMessage(500, SyncProductMessage::OP_DELETE),
        ], $this->messages());
    }

    public function testChangesUpToTheThresholdAreSentAsProducts(): void
    {
        $scheduler = $this->scheduler();
        for ($productId = 1; $productId <= SyncScheduler::MASS_CHANGE_THRESHOLD; ++$productId) {
            $scheduler->queueProduct(productId: $productId);
        }

        $scheduler->dispatchPending();

        $this->assertCount(SyncScheduler::MASS_CHANGE_THRESHOLD, $this->messages());
        $this->assertContainsOnlyInstancesOf(SyncProductMessage::class, $this->messages());
    }

    public function testAFullSyncIsNotQueuedForAStoreWithoutConnection(): void
    {
        $scheduler = $this->scheduler(apiKey: '');

        $scheduler->requestFullSync();
        $scheduler->dispatchPending();

        $this->assertSame([], $this->dispatched);
    }

    /**
     * @param list<Agent001Setting>|null $settings
     */
    private function scheduler(?array $settings = null, string $apiKey = 'api-key'): SyncScheduler
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            if (null !== $this->failure) {
                throw $this->failure;
            }
            $envelope = Envelope::wrap($message);
            $this->dispatched[] = $envelope;

            return $envelope;
        });
        $settingRepository = $this->createMock(Agent001SettingRepository::class);
        $settingRepository->method('findWithAgent')->willReturn($settings ?? [$this->setting('WEB')]);
        $connectionRepository = $this->createMock(Agent001ConnectionRepository::class);
        $connectionRepository->method('apiKey')->willReturn($apiKey);

        return new SyncScheduler(
            messageBus: $bus,
            settingRepository: $settingRepository,
            connectionRepository: $connectionRepository,
            cache: $this->cache,
            logger: new NullLogger(),
        );
    }

    private function setting(string $channelCode, bool $setupCompleted = true): Agent001Setting
    {
        $setting = new Agent001Setting($channelCode);
        $setting->assignAgent('0198a6c2-1b3e-7c11-9d2a-3f4b5c6d7e8f', 'token', true, 'https://shop.test');
        $setting->setSetupCompleted($setupCompleted);

        return $setting;
    }

    /**
     * @return list<object>
     */
    private function messages(): array
    {
        return array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $this->dispatched);
    }
}
