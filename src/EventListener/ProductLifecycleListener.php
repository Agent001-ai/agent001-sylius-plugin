<?php

declare(strict_types=1);

namespace Agent001\SyliusAiAssistantPlugin\EventListener;

use Agent001\SyliusAiAssistantPlugin\Message\SyncProductMessage;
use Agent001\SyliusAiAssistantPlugin\Sync\SyncScheduler;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Sylius\Component\Core\Model\ChannelPricingInterface;
use Sylius\Component\Core\Model\ProductImageInterface;
use Sylius\Component\Core\Model\ProductInterface;
use Sylius\Component\Core\Model\ProductTaxonInterface;
use Sylius\Component\Core\Model\ProductVariantInterface;
use Sylius\Component\Product\Model\ProductTranslationInterface;
use Sylius\Component\Product\Model\ProductVariantTranslationInterface;
use Sylius\Component\Taxonomy\Model\TaxonInterface;
use Sylius\Component\Taxonomy\Model\TaxonTranslationInterface;

#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class ProductLifecycleListener
{
    /** @var \SplObjectStorage<ProductInterface, null> */
    private \SplObjectStorage $changed;

    /** @var array<int, true> */
    private array $deleted = [];

    private bool $taxonsChanged = false;

    public function __construct(
        private readonly SyncScheduler $scheduler,
    ) {
        $this->changed = new \SplObjectStorage();
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $this->changed = new \SplObjectStorage();
        $this->deleted = [];
        $this->taxonsChanged = false;
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();

        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof ProductInterface && null !== $entity->getId()) {
                $this->deleted[(int) $entity->getId()] = true;

                continue;
            }
            $this->collect($entity);
        }

        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            $this->collect($entity);
        }

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            $this->collect($entity);
        }

        foreach ($unitOfWork->getScheduledCollectionUpdates() as $collection) {
            $this->collect($collection->getOwner());
        }

        foreach ($unitOfWork->getScheduledCollectionDeletions() as $collection) {
            $this->collect($collection->getOwner());
        }
    }

    public function postFlush(): void
    {
        foreach (array_keys($this->deleted) as $productId) {
            $this->scheduler->queueProduct(productId: $productId, operation: SyncProductMessage::OP_DELETE);
        }
        foreach ($this->changed as $product) {
            $this->scheduler->queueProduct(productId: (int) $product->getId());
        }
        if ($this->taxonsChanged) {
            $this->scheduler->requestFullSync();
        }

        $this->changed = new \SplObjectStorage();
        $this->deleted = [];
        $this->taxonsChanged = false;
    }

    private function collect(?object $entity): void
    {
        if ($entity instanceof TaxonInterface || $entity instanceof TaxonTranslationInterface) {
            $this->taxonsChanged = true;

            return;
        }

        $product = $this->product($entity);
        if ($product instanceof ProductInterface) {
            $this->changed->attach($product);
        }
    }

    private function product(?object $entity): ?object
    {
        return match (true) {
            $entity instanceof ProductInterface => $entity,
            $entity instanceof ProductTranslationInterface,
            $entity instanceof ProductVariantTranslationInterface => $this->product($entity->getTranslatable()),
            $entity instanceof ProductVariantInterface => $entity->getProduct(),
            $entity instanceof ChannelPricingInterface => $entity->getProductVariant()?->getProduct(),
            $entity instanceof ProductImageInterface => $entity->getOwner(),
            $entity instanceof ProductTaxonInterface => $entity->getProduct(),
            default => null,
        };
    }
}
