<?php

declare(strict_types=1);

namespace Agent001\SyliusAiAssistantPlugin\Sync;

use Agent001\SyliusAiAssistantPlugin\Message\RefreshCatalogMessage;
use Agent001\SyliusAiAssistantPlugin\Message\SyncProductMessage;
use Agent001\SyliusAiAssistantPlugin\Repository\Agent001ConnectionRepository;
use Agent001\SyliusAiAssistantPlugin\Repository\Agent001SettingRepository;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Exception\ExceptionInterface as MessengerException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

#[AsEventListener(event: KernelEvents::TERMINATE, method: 'dispatchPending')]
#[AsEventListener(event: ConsoleEvents::TERMINATE, method: 'dispatchPending')]
#[AsEventListener(event: WorkerMessageHandledEvent::class, method: 'dispatchPending')]
#[AsEventListener(event: WorkerMessageFailedEvent::class, method: 'dispatchPending')]
final class SyncScheduler
{
    public const MASS_CHANGE_THRESHOLD = 50;

    public const FULL_SYNC_DELAY_SECONDS = 60;

    public const FULL_SYNC_PENDING_TTL_SECONDS = 7200;

    private const PENDING_PREFIX = 'agent001_sylius_ai_assistant_full_sync_pending_';

    /** @var array<int, string> */
    private array $products = [];

    private bool $fullSyncRequested = false;

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly Agent001SettingRepository $settingRepository,
        private readonly Agent001ConnectionRepository $connectionRepository,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function queueProduct(int $productId, string $operation = SyncProductMessage::OP_UPSERT): void
    {
        if ($productId <= 0) {
            return;
        }

        if (SyncProductMessage::OP_DELETE === $operation) {
            $this->products[$productId] = $operation;

            return;
        }

        $this->products[$productId] ??= $operation;
    }

    public function requestFullSync(): void
    {
        $this->fullSyncRequested = true;
    }

    public function dispatchPending(): void
    {
        $products = $this->products;
        $fullSyncRequested = $this->fullSyncRequested;
        $this->products = [];
        $this->fullSyncRequested = false;

        $upserts = array_filter(
            $products,
            static fn (string $operation): bool => SyncProductMessage::OP_UPSERT === $operation,
        );
        if (count($upserts) > self::MASS_CHANGE_THRESHOLD) {
            $fullSyncRequested = true;
            $products = array_diff_key($products, $upserts);
        }

        if ($fullSyncRequested) {
            $this->dispatchFullSyncs();
        }

        foreach ($products as $productId => $operation) {
            $this->dispatchProduct(message: new SyncProductMessage(productId: $productId, operation: $operation));
        }
    }

    public function holdFullSync(string $channelCode): void
    {
        $this->hold(item: $this->cache->getItem(self::pendingKey(channelCode: $channelCode)));
    }

    public function releaseFullSync(string $channelCode): void
    {
        $this->cache->deleteItem(self::pendingKey(channelCode: $channelCode));
    }

    private function dispatchFullSyncs(): void
    {
        if (empty($this->connectionRepository->apiKey())) {
            return;
        }

        foreach ($this->settingRepository->findWithAgent() as $setting) {
            if ($setting->isSetupCompleted()) {
                $this->dispatchFullSync(channelCode: $setting->getChannelCode());
            }
        }
    }

    private function dispatchFullSync(string $channelCode): void
    {
        $pending = $this->cache->getItem(self::pendingKey(channelCode: $channelCode));
        if ($pending->isHit()) {
            return;
        }

        $this->hold(item: $pending);

        try {
            $this->messageBus->dispatch(new Envelope(
                new RefreshCatalogMessage(channelCode: $channelCode),
                [new DelayStamp(self::FULL_SYNC_DELAY_SECONDS * 1000)],
            ));
        } catch (\Throwable $exception) {
            $this->releaseFullSync(channelCode: $channelCode);
            if (!$exception instanceof MessengerException) {
                throw $exception;
            }

            $this->logger->error('Agent001 full synchronization could not be queued, the nightly sync runs it.', [
                'channel' => $channelCode,
                'exception' => $exception,
            ]);
        }
    }

    private function dispatchProduct(SyncProductMessage $message): void
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (MessengerException $exception) {
            $this->logger->error('Agent001 product sync failed, the nightly sync resends it.', [
                'product_id' => $message->productId,
                'operation' => $message->operation,
                'exception' => $exception,
            ]);
        }
    }

    private function hold(CacheItemInterface $item): void
    {
        $item->set(1);
        $item->expiresAfter(self::FULL_SYNC_PENDING_TTL_SECONDS);
        $this->cache->save($item);
    }

    private static function pendingKey(string $channelCode): string
    {
        return self::PENDING_PREFIX . hash('sha256', $channelCode);
    }
}
