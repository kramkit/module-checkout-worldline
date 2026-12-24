<?php
declare(strict_types=1);

namespace KramKit\CheckoutWorldline\Model;

use Magento\Checkout\Model\Session;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Math\Random;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Model\StoreManagerInterface;
use Worldline\PaymentCore\Model\QuoteRestoration;

class Handoff
{
    private const SESSION_KEY = 'kramkit_worldline_handoff';
    private const LIFETIME_SECONDS = 120;

    public function __construct(
        private readonly Session $checkout,
        private readonly CustomerSession $customer,
        private readonly StoreManagerInterface $stores,
        private readonly CartRepositoryInterface $carts,
        private readonly Random $random,
        private readonly Settings $settings,
        private readonly HostedUrl $hostedUrl,
        private readonly QuoteRestoration $restoration
    ) {
    }

    public function canStart(Quote $quote): bool
    {
        return $this->belongsToShopper($quote) && $quote->getIsActive()
            && (int)$quote->getId() === (int)$this->checkout->getQuoteId();
    }

    public function nonce(): string
    {
        return $this->random->getRandomString(32, '0123456789abcdef');
    }

    public function snapshot(Quote $quote): array
    {
        $items = [];
        foreach ($quote->getAllItems() as $item) {
            $options = [];
            foreach ($item->getOptionsByCode() as $code => $option) {
                if (!$option->isDeleted()) {
                    $options[$code] = (string)$option->getValue();
                }
            }
            ksort($options);
            $items[(int)$item->getId()] = [
                (int)$item->getProductId(), (string)$item->getSku(), (float)$item->getQty(), $options,
            ];
        }
        ksort($items);
        return [
            $items,
            (string)$quote->getPayment()->getMethod(),
            $quote->isVirtual() ? '' : (string)$quote->getShippingAddress()->getShippingMethod(),
            (string)$quote->getQuoteCurrencyCode(),
            (string)$quote->getBaseCurrencyCode(),
            (float)$quote->getGrandTotal(),
            (float)$quote->getBaseGrandTotal(),
        ];
    }

    public function record(Quote $quote, array $approvedCart, string $nonce, string $url, bool $production): void
    {
        if (!$this->belongsToShopper($quote) || !$this->isPending($quote) || $quote->getIsActive()
            || (string)$quote->getReservedOrderId() === '' || $approvedCart !== $this->snapshot($quote)
            || !$this->hostedUrl->isAllowed($url, $production)) {
            throw new LocalizedException(__('Worldline did not return a valid payment page.'));
        }
        $this->checkout->setData(self::SESSION_KEY, [
            'nonce' => $nonce,
            'expires' => time() + self::LIFETIME_SECONDS,
            'quote' => (int)$quote->getId(),
            'store' => (int)$quote->getStoreId(),
            'customer' => (int)$quote->getCustomerId(),
            'order' => (string)$quote->getReservedOrderId(),
            'cart' => $approvedCart,
            'production' => $production,
            'url' => $url,
        ]);
    }

    public function consume(string $nonce): ?string
    {
        $grant = $this->checkout->getData(self::SESSION_KEY);
        if (!is_array($grant) || !is_string($grant['nonce'] ?? null)
            || !preg_match('/^[0-9a-f]{32}$/D', $nonce) || !hash_equals($grant['nonce'], $nonce)) {
            return null;
        }
        $this->checkout->unsetData(self::SESSION_KEY);

        /** @var Quote $quote */
        $quote = $this->carts->get($grant['quote']);
        if (!$this->belongsToShopper($quote) || !$this->isPending($quote) || $quote->getIsActive()
            || (int)$quote->getStoreId() !== $grant['store'] || (int)$quote->getCustomerId() !== $grant['customer']
            || (string)$quote->getReservedOrderId() !== $grant['order']) {
            return null;
        }
        $production = $this->settings->production((int)$quote->getStoreId());
        if ($grant['expires'] < time() || $grant['production'] !== $production
            || !$this->hostedUrl->isAllowed($grant['url'], $production)
            || $grant['cart'] !== $this->snapshot($quote)
            || !$this->settings->available((string)$quote->getPayment()->getMethod(), (int)$quote->getStoreId())) {
            $this->recover($quote);
            return null;
        }

        return $grant['url'];
    }

    public function recover(Quote $quote): void
    {
        if ($this->belongsToShopper($quote) && $this->isPending($quote) && !$quote->getIsActive()) {
            $this->restoration->shiftQuoteId();
            $this->restoration->restoreQuote();
        }
    }

    private function isPending(Quote $quote): bool
    {
        return (int)$this->checkout->getWlQuoteRecoveryId() === (int)$quote->getId()
            && !(int)$this->checkout->getQuoteId();
    }

    private function belongsToShopper(Quote $quote): bool
    {
        return (int)$quote->getId() > 0 && (int)$quote->getStoreId() === (int)$this->stores->getStore()->getId()
            && (int)$quote->getCustomerId() === (int)$this->customer->getCustomerId();
    }
}
