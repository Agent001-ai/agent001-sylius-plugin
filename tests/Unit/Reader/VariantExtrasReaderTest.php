<?php

declare(strict_types=1);

namespace Tests\Agent001\SyliusAiAssistantPlugin\Unit\Reader;

use Agent001\SyliusAiAssistantPlugin\Reader\VariantExtrasReader;
use PHPUnit\Framework\TestCase;
use Sylius\Bundle\MoneyBundle\Formatter\MoneyFormatter;
use Sylius\Component\Core\Calculator\ProductVariantPricesCalculatorInterface;
use Sylius\Component\Core\Model\CatalogPromotion;
use Sylius\Component\Core\Model\Channel;
use Sylius\Component\Core\Model\ChannelPriceHistoryConfig;
use Sylius\Component\Core\Model\ChannelPricing;
use Sylius\Component\Core\Model\ProductVariant;
use Sylius\Component\Currency\Model\Currency;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;

final class VariantExtrasReaderTest extends TestCase
{
    public function testARegularPriceHasNoDiscounts(): void
    {
        [$variant, $channel] = $this->variant(price: 5000, originalPrice: 5000);

        $this->assertSame([], $this->reader()->discounts(variant: $variant, channel: $channel, locale: 'en_US'));
    }

    public function testAVariantWithoutOriginalPriceHasNoDiscounts(): void
    {
        [$variant, $channel] = $this->variant(price: 5000, originalPrice: null);

        $this->assertSame([], $this->reader()->discounts(variant: $variant, channel: $channel, locale: 'en_US'));
    }

    public function testADiscountNamesTheCatalogPromotionsInTheChannelLanguage(): void
    {
        [$variant, $channel, $pricing] = $this->variant(price: 4600, originalPrice: 5000);
        $pricing->addAppliedPromotion($this->promotion(code: 'BF', pl: 'Black Friday', en: 'Black Friday EN'));
        $pricing->addAppliedPromotion($this->promotion(code: 'WINTER', pl: 'Zima', en: 'Winter'));

        $this->assertSame(
            [sprintf(
                'Promocja Black Friday, Zima: %s zamiast %s',
                $this->money(amount: 4600, currency: 'PLN', locale: 'pl_PL'),
                $this->money(amount: 5000, currency: 'PLN', locale: 'pl_PL'),
            )],
            $this->reader()->discounts(variant: $variant, channel: $channel, locale: 'pl_PL'),
        );
    }

    public function testADiscountWithoutPromotionsAndTheLowestPriceBeforeIt(): void
    {
        [$variant, $channel] = $this->variant(price: 4600, originalPrice: 5000, currency: 'USD');
        $config = new ChannelPriceHistoryConfig();
        $config->setLowestPriceForDiscountedProductsCheckingPeriod(14);
        $channel->setChannelPriceHistoryConfig($config);

        $this->assertSame([
            sprintf(
                'Promotion: %s instead of %s',
                $this->money(amount: 4600, currency: 'USD', locale: 'en_US'),
                $this->money(amount: 5000, currency: 'USD', locale: 'en_US'),
            ),
            sprintf(
                'Lowest price in the 14 days before the discount: %s',
                $this->money(amount: 4500, currency: 'USD', locale: 'en_US'),
            ),
        ], $this->reader(lowestPrice: 4500)->discounts(variant: $variant, channel: $channel, locale: 'en_US'));
    }

    public function testCustomFieldsCarryPositiveDimensionsOnly(): void
    {
        [$variant] = $this->variant(price: 100, originalPrice: null);
        $variant->setWeight(1.25);
        $variant->setWidth(30.0);
        $variant->setHeight(0.0);
        $variant->setDepth(null);

        $this->assertSame([
            ['name' => 'Waga', 'values' => ['1.25']],
            ['name' => 'Szerokość', 'values' => ['30']],
        ], $this->reader()->customFields(variant: $variant, locale: 'pl_PL'));
    }

    private function money(int $amount, string $currency, string $locale): string
    {
        $text = (new MoneyFormatter())->format($amount, $currency, $locale);

        return trim(str_replace(["\u{00A0}", "\u{202F}"], ' ', $text));
    }

    private function reader(?int $lowestPrice = null): VariantExtrasReader
    {
        $translator = new Translator('en_US');
        $translator->addLoader('yaml', new YamlFileLoader());
        foreach (['en', 'pl'] as $locale) {
            $translator->addResource('yaml', __DIR__ . '/../../../translations/messages.' . $locale . '.yaml', $locale);
        }

        $calculator = $this->createMock(ProductVariantPricesCalculatorInterface::class);
        $calculator->method('calculateLowestPriceBeforeDiscount')->willReturn($lowestPrice);

        return new VariantExtrasReader(
            translator: $translator,
            moneyFormatter: new MoneyFormatter(),
            pricesCalculator: $calculator,
        );
    }

    /**
     * @return array{ProductVariant, Channel, ChannelPricing}
     */
    private function variant(int $price, ?int $originalPrice, string $currency = 'PLN'): array
    {
        $baseCurrency = new Currency();
        $baseCurrency->setCode($currency);
        $channel = new Channel();
        $channel->setCode('WEB');
        $channel->setBaseCurrency($baseCurrency);

        $pricing = new ChannelPricing();
        $pricing->setChannelCode('WEB');
        $pricing->setPrice($price);
        $pricing->setOriginalPrice($originalPrice);

        $variant = new ProductVariant();
        $variant->addChannelPricing($pricing);

        return [$variant, $channel, $pricing];
    }

    private function promotion(string $code, string $pl, string $en): CatalogPromotion
    {
        $promotion = new CatalogPromotion();
        $promotion->setCode($code);
        $promotion->setName($code);
        foreach (['pl_PL' => $pl, 'en_US' => $en] as $locale => $label) {
            $promotion->setCurrentLocale($locale);
            $promotion->setFallbackLocale($locale);
            $promotion->setLabel($label);
        }

        return $promotion;
    }
}
