<?php
declare(strict_types=1);

namespace KramKit\CheckoutWorldline\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\ScopeInterface;
use Worldline\PaymentCore\Model\Config\WorldlineConfig;

class Settings
{
    public const HOSTED = 'worldline_hosted_checkout';

    private const BUTTONS = [
        'worldline_redirect_payment_5405' => 'Worldline Alipay+',
        'worldline_redirect_payment_3012' => 'Worldline Bancontact',
        'worldline_redirect_payment_5408' => 'Worldline bank transfer',
        'worldline_redirect_payment_5001' => 'Worldline Bizum',
        'worldline_redirect_payment_5406' => 'Worldline EPS',
        'worldline_redirect_payment_809' => 'Worldline iDEAL | Wero',
        'worldline_redirect_payment_5700' => 'Worldline Intersolve',
        'worldline_redirect_payment_3301' => 'Worldline Klarna Pay Now',
        'worldline_redirect_payment_3302' => 'Worldline Klarna Pay Later',
        'worldline_redirect_payment_3303' => 'Worldline Klarna Financing',
        'worldline_redirect_payment_5908' => 'Worldline MB Way',
        'worldline_redirect_payment_5500' => 'Worldline Multibanco',
        'worldline_redirect_payment_840' => 'Worldline PayPal',
        'worldline_redirect_payment_3203' => 'Worldline PostFinance Pay',
        'worldline_redirect_payment_3124' => 'Worldline Przelewy24',
        'worldline_redirect_payment_5407' => 'Worldline TWINT',
        'worldline_redirect_payment_5404' => 'Worldline WeChat Pay',
        'worldline_redirect_payment_900' => 'Worldline Wero',
    ];

    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly Manager $modules
    ) {
    }

    public function labels(): array
    {
        $labels = [self::HOSTED => (string)__('Worldline hosted checkout')];
        if ($this->modules->isEnabled('Worldline_RedirectPayment')) {
            $labels += array_map(static fn (string $label): string => (string)__($label), self::BUTTONS);
        }
        return $labels;
    }

    public function available(string $code, int $storeId): bool
    {
        if ($storeId <= 0 || !$this->modules->isEnabled('Worldline_PaymentCore')
            || !$this->modules->isEnabled('Worldline_HostedCheckout')
            || ($code !== self::HOSTED && !isset(self::BUTTONS[$code]))
            || !$this->flag("payment/$code/active", $storeId)) {
            return false;
        }
        if ($code === self::HOSTED) {
            if ($this->flag('payment/worldline_hosted_checkout_vault/active', $storeId)) {
                return false;
            }
        } elseif (!$this->modules->isEnabled('Worldline_RedirectPayment')
            || !$this->flag('payment/worldline_redirect_payment/active', $storeId)
            || $this->flag('payment/worldline_redirect_payment_vault/active', $storeId)) {
            return false;
        }

        $suffix = $this->production($storeId) ? '_prod' : '';
        foreach ([WorldlineConfig::MERCHANT_ID, WorldlineConfig::API_KEY, WorldlineConfig::API_SECRET] as $path) {
            if (trim((string)$this->config->getValue($path . $suffix, ScopeInterface::SCOPE_STORE, $storeId)) === '') {
                return false;
            }
        }
        return true;
    }

    public function production(int $storeId): bool
    {
        return $this->flag(WorldlineConfig::MODE, $storeId);
    }

    private function flag(string $path, int $storeId): bool
    {
        return $this->config->isSetFlag($path, ScopeInterface::SCOPE_STORE, $storeId);
    }
}
