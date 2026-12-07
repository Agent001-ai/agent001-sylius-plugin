<?php

declare(strict_types=1);

namespace Agent001\SyliusAiAssistantPlugin\Reader;

use Sylius\Bundle\MoneyBundle\Formatter\MoneyFormatterInterface;
use Sylius\Component\Core\Calculator\ProductVariantPricesCalculatorInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\Component\Core\Model\ProductVariantInterface;
use Sylius\Component\Promotion\Model\CatalogPromotionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class VariantExtrasReader
{
    public const MAX_DISCOUNTS = 10;

    public const MAX_TEXT_LENGTH = 500;

    private const DEFAULT_CHECKING_PERIOD_DAYS = 30;

    private const TRANSLATION_PREFIX = 'agent001_sylius_ai_assistant.payload.';

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly MoneyFormatterInterface $moneyFormatter,
        private readonly ProductVariantPricesCalculatorInterface $pricesCalculator,
    ) {
    }

    /**
     * @return list<string>
     */
    public function discounts(ProductVariantInterface $variant, ChannelInterface $channel, string $locale): array
    {
        $pricing = $variant->getChannelPricingForChannel($channel);
        $currency = $channel->getBaseCurrency()?->getCode();
        $price = $pricing?->getPrice();
        $originalPrice = $pricing?->getOriginalPrice();
        if (null === $pricing || null === $currency || null === $price || null === $originalPrice) {
            return [];
        }
        if ($price >= $originalPrice) {
            return [];
        }

        $names = [];
        foreach ($pricing->getAppliedPromotions() as $promotion) {
            $name = $this->promotionName(promotion: $promotion, locale: $locale);
            if (!empty($name)) {
                $names[$name] = $name;
            }
        }

        $parameters = [
            '%price%' => $this->money(amount: $price, currency: $currency, locale: $locale),
            '%regular_price%' => $this->money(amount: $originalPrice, currency: $currency, locale: $locale),
        ];
        $discounts = [
            empty($names)
                ? $this->text(id: 'promotion', parameters: $parameters, locale: $locale)
                : $this->text(
                    id: 'named_promotion',
                    parameters: $parameters + ['%names%' => implode(', ', $names)],
                    locale: $locale,
                ),
        ];

        $lowestPrice = $this->pricesCalculator->calculateLowestPriceBeforeDiscount($variant, ['channel' => $channel]);
        if (null !== $lowestPrice) {
            $days = $channel->getChannelPriceHistoryConfig()?->getLowestPriceForDiscountedProductsCheckingPeriod();
            $discounts[] = $this->text(id: 'lowest_price', parameters: [
                '%days%' => (string) ($days ?? self::DEFAULT_CHECKING_PERIOD_DAYS),
                '%price%' => $this->money(amount: $lowestPrice, currency: $currency, locale: $locale),
            ], locale: $locale);
        }

        return array_slice($discounts, 0, self::MAX_DISCOUNTS);
    }

    /**
     * @return list<array{name: string, values: list<string>}>
     */
    public function customFields(ProductVariantInterface $variant, string $locale): array
    {
        $dimensions = [
            'weight' => $variant->getWeight(),
            'width' => $variant->getWidth(),
            'height' => $variant->getHeight(),
            'depth' => $variant->getDepth(),
        ];

        $fields = [];
        foreach ($dimensions as $dimension => $value) {
            if (null === $value || $value <= 0) {
                continue;
            }

            $fields[] = [
                'name' => $this->translator->trans(self::TRANSLATION_PREFIX . $dimension, [], null, $locale),
                'values' => [$this->number(value: $value)],
            ];
        }

        return $fields;
    }

    private function promotionName(mixed $promotion, string $locale): string
    {
        if (!$promotion instanceof CatalogPromotionInterface) {
            return '';
        }

        $label = $promotion->getTranslation($locale)->getLabel();

        return trim((string) ($label ?? $promotion->getName()));
    }

    /**
     * @param array<string, string> $parameters
     */
    private function text(string $id, array $parameters, string $locale): string
    {
        $text = $this->translator->trans(self::TRANSLATION_PREFIX . $id, $parameters, null, $locale);

        return mb_substr($text, 0, self::MAX_TEXT_LENGTH);
    }

    private function money(int $amount, string $currency, string $locale): string
    {
        $text = $this->moneyFormatter->format($amount, $currency, $locale);

        return trim(str_replace(["\u{00A0}", "\u{202F}"], ' ', $text));
    }

    private function number(float $value): string
    {
        $text = number_format($value, 3, '.', '');

        return rtrim(rtrim($text, '0'), '.');
    }
}
