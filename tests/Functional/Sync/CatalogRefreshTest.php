<?php

declare(strict_types=1);

namespace Tests\Agent001\SyliusAiAssistantPlugin\Functional\Sync;

use Agent001\SyliusAiAssistantPlugin\Entity\Agent001Setting;
use Agent001\SyliusAiAssistantPlugin\Exception\CatalogSyncLockedException;
use Agent001\SyliusAiAssistantPlugin\Message\RefreshCatalogMessage;
use Agent001\SyliusAiAssistantPlugin\Message\SyncProductMessage;
use Agent001\SyliusAiAssistantPlugin\MessageHandler\RefreshCatalogMessageHandler;
use Agent001\SyliusAiAssistantPlugin\Sync\SyncScheduler;
use Sylius\Bundle\CoreBundle\CatalogPromotion\Command\ApplyCatalogPromotionsOnVariants;
use Sylius\Component\Core\Model\CatalogPromotionInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\ChannelPricingInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\ProductVariantInterface;
use Sylius\Component\Core\Model\TaxonInterface;
use Sylius\Component\Product\Factory\ProductFactoryInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Tests\Agent001\SyliusAiAssistantPlugin\Functional\FunctionalTestCase;

final class CatalogRefreshTest extends FunctionalTestCase
{
    private const PROMOTION_CODE = 'AGENT001_FT_PROMOTION';

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->removePromotion();
        $this->purge();
    }

    protected function tearDown(): void
    {
        if (static::$booted) {
            $this->removePromotion();
        }

        parent::tearDown();
    }

    public function testAnEndedCatalogPromotionSendsTheProductOnceAfterTheWorkerMessage(): void
    {
        $channel = $this->createChannel();
        $product = $this->createProduct(channel: $channel, code: 'PROMO');
        $variant = $this->variant(product: $product);
        $pricing = $variant->getChannelPricingForChannel($channel);
        self::assertInstanceOf(ChannelPricingInterface::class, $pricing);
        $pricing->setPrice(1500);
        $pricing->setOriginalPrice(2000);
        $pricing->addAppliedPromotion($this->createPromotion());
        $this->entityManager()->flush();
        $this->endRequest();
        $this->takeQueuedMessages();

        $commandBus = self::getContainer()->get('sylius.command_bus');
        self::assertInstanceOf(MessageBusInterface::class, $commandBus);
        $commandBus->dispatch(new Envelope(
            new ApplyCatalogPromotionsOnVariants([(string) $variant->getCode()]),
            [new ReceivedStamp('main')],
        ));

        $this->assertSame([], $this->queuedMessages());
        $this->endRequest();
        $this->assertEquals([new SyncProductMessage((int) $product->getId())], $this->takeQueuedMessages());
        $this->entityManager()->refresh($pricing);
        $this->assertSame(2000, $pricing->getPrice());
    }

    public function testADeletedProductIsDeletedInAgent001WithTheIdItHad(): void
    {
        $channel = $this->createChannel();
        $this->connectStore();
        $this->createSetting();
        $product = $this->createProduct(channel: $channel, code: 'DELETED');
        $productId = (int) $product->getId();
        $this->endRequest();
        $this->takeQueuedMessages();

        $this->entityManager()->remove($product);
        $this->entityManager()->flush();
        $this->endRequest();

        $this->assertEquals(
            [new SyncProductMessage($productId, SyncProductMessage::OP_DELETE)],
            $this->queuedMessages(),
        );
        $this->consume();
        $this->assertContains(sprintf('DELETE /api/v1/ingest/products/%d', $productId), $this->backend()->calls());
        $this->assertNotContains('DELETE /api/v1/ingest/products/0', $this->backend()->calls());
    }

    public function testAnUntrackedVariantWithoutStockIsUpsertedInsteadOfDeleted(): void
    {
        $channel = $this->createChannel();
        $this->connectStore();
        $this->createSetting();
        $product = $this->createProduct(channel: $channel, code: 'UNTRACKED');
        $variant = $this->variant(product: $product);
        $variant->setTracked(false);
        $variant->setOnHand(0);
        $this->entityManager()->flush();
        $this->endRequest();

        $this->assertEquals([new SyncProductMessage((int) $product->getId())], $this->queuedMessages());
        $this->consume();
        $path = sprintf('/api/v1/ingest/products/%d', (int) $product->getId());
        $this->assertContains('PUT ' . $path, $this->backend()->calls());
        $this->assertNotContains('DELETE ' . $path, $this->backend()->calls());
    }

    public function testATaxonChangeQueuesOneDelayedFullSyncThatWaitsForARunningOne(): void
    {
        $this->createChannel();
        $this->connectStore();
        $setting = $this->createSetting();
        $setting->reportSync(Agent001Setting::STATUS_READING, 'agent001_sylius_ai_assistant.sync.starting', 0);
        $this->entityManager()->flush();

        $this->createTaxon();
        $this->endRequest();
        $this->assertEquals([new RefreshCatalogMessage(self::CHANNEL_CODE)], $this->queuedMessages());
        $delay = $this->transport()->getSent()[0]->last(DelayStamp::class);
        self::assertInstanceOf(DelayStamp::class, $delay);
        $this->assertSame(SyncScheduler::FULL_SYNC_DELAY_SECONDS * 1000, $delay->getDelay());
        $this->takeQueuedMessages();

        $this->requestFullSync();
        $this->assertSame([], $this->queuedMessages());

        try {
            $this->refreshHandler()(new RefreshCatalogMessage(self::CHANNEL_CODE));
            $this->fail('A full synchronization started next to a running one.');
        } catch (CatalogSyncLockedException) {
        }
        $this->assertNotContains('POST /api/v1/ingest', $this->backend()->calls());

        $this->requestFullSync();
        $this->assertSame([], $this->queuedMessages());

        $setting = $this->setting();
        self::assertNotNull($setting);
        $setting->finishSync(true, 'agent001_sylius_ai_assistant.sync.synced', new \DateTimeImmutable());
        $this->entityManager()->flush();

        $this->refreshHandler()(new RefreshCatalogMessage(self::CHANNEL_CODE));
        $this->assertContains('POST /api/v1/ingest', $this->backend()->calls());
        $this->assertSame(Agent001Setting::STATUS_INDEXING, $this->setting()?->getSyncStatus());
        $this->takeQueuedMessages();

        $this->requestFullSync();
        $this->assertEquals([new RefreshCatalogMessage(self::CHANNEL_CODE)], $this->queuedMessages());
    }

    public function testAMassChangeQueuesOneFullSyncInsteadOfProductMessages(): void
    {
        $channel = $this->createChannel();
        $this->connectStore();
        $this->createSetting();

        for ($index = 0; $index <= SyncScheduler::MASS_CHANGE_THRESHOLD; ++$index) {
            $this->createProduct(channel: $channel, code: 'MASS_' . $index, flush: false);
        }
        $this->entityManager()->flush();
        $this->endRequest();

        $this->assertEquals([new RefreshCatalogMessage(self::CHANNEL_CODE)], $this->takeQueuedMessages());
    }

    private function createProduct(ChannelInterface $channel, string $code, bool $flush = true): ProductInterface
    {
        $factory = self::getContainer()->get('sylius.factory.product');
        self::assertInstanceOf(ProductFactoryInterface::class, $factory);
        $product = $factory->createWithVariant();
        self::assertInstanceOf(ProductInterface::class, $product);
        $product->setCurrentLocale(self::LOCALE);
        $product->setFallbackLocale(self::LOCALE);
        $product->setCode(self::PRODUCT_PREFIX . $code);
        $product->setName('Product ' . $code);
        $product->setSlug(strtolower('agent001-ft-' . str_replace('_', '-', $code)));
        $product->addChannel($channel);

        $variant = $this->variant(product: $product);
        $variant->setCode(self::PRODUCT_PREFIX . $code);
        $variant->setTracked(true);
        $variant->setOnHand(5);
        $pricing = $this->factory('sylius.factory.channel_pricing')->createNew();
        self::assertInstanceOf(ChannelPricingInterface::class, $pricing);
        $pricing->setChannelCode((string) $channel->getCode());
        $pricing->setPrice(2000);
        $variant->addChannelPricing($pricing);

        $this->entityManager()->persist($product);
        if ($flush) {
            $this->entityManager()->flush();
        }

        return $product;
    }

    private function variant(ProductInterface $product): ProductVariantInterface
    {
        $variant = $product->getVariants()->first();
        self::assertInstanceOf(ProductVariantInterface::class, $variant);

        return $variant;
    }

    private function createPromotion(): CatalogPromotionInterface
    {
        $promotion = $this->factory('sylius.factory.catalog_promotion')->createNew();
        self::assertInstanceOf(CatalogPromotionInterface::class, $promotion);
        $promotion->setCode(self::PROMOTION_CODE);
        $promotion->setName('Ended promotion');
        $promotion->setEnabled(false);
        $this->entityManager()->persist($promotion);

        return $promotion;
    }

    private function createTaxon(): void
    {
        $taxon = $this->factory('sylius.factory.taxon')->createNew();
        self::assertInstanceOf(TaxonInterface::class, $taxon);
        $taxon->setCode(self::PRODUCT_PREFIX . 'TAXON');
        $taxon->setCurrentLocale(self::LOCALE);
        $taxon->setFallbackLocale(self::LOCALE);
        $taxon->setName('Agent001 taxon');
        $taxon->setSlug('agent001-ft-taxon');
        $this->entityManager()->persist($taxon);
        $this->entityManager()->flush();
    }

    private function requestFullSync(): void
    {
        $scheduler = self::getContainer()->get(SyncScheduler::class);
        self::assertInstanceOf(SyncScheduler::class, $scheduler);
        $scheduler->requestFullSync();
        $this->endRequest();
    }

    private function refreshHandler(): RefreshCatalogMessageHandler
    {
        $handler = self::getContainer()->get(RefreshCatalogMessageHandler::class);
        self::assertInstanceOf(RefreshCatalogMessageHandler::class, $handler);

        return $handler;
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get(self::TRANSPORT);
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function consume(): void
    {
        $worker = new CommandTester((new Application(self::$kernel))->find('messenger:consume'));
        $worker->execute([
            'receivers' => ['agent001_sylius_ai_assistant_test'],
            '--limit' => 1,
            '--time-limit' => 1,
            '--no-reset' => true,
        ]);
        $this->assertSame(Command::SUCCESS, $worker->getStatusCode());
    }

    private function removePromotion(): void
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();
        $promotion = $entityManager->getRepository(CatalogPromotionInterface::class)
            ->findOneBy(['code' => self::PROMOTION_CODE]);
        if (null === $promotion) {
            return;
        }

        $connection = $entityManager->getConnection();
        $connection->executeStatement(
            'DELETE FROM sylius_channel_pricing_catalog_promotions WHERE catalog_promotion_id = ?',
            [$promotion->getId()],
        );
        $entityManager->remove($promotion);
        $entityManager->flush();
    }
}
