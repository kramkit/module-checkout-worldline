<?php
declare(strict_types=1);

namespace KramKit\CheckoutWorldline\Test\Unit;

use KramKit\CheckoutWorldline\Model\Handoff;
use KramKit\CheckoutWorldline\Model\Settings;
use KramKit\CheckoutWorldline\Model\WorldlineContinuation;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManager\TMapFactory;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\PaymentInterfaceFactory;
use Magento\Quote\Model\CartMutexInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Payment;
use Magento\Quote\Model\QuoteIdToMaskedQuoteIdInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Worldline\HostedCheckout\Api\RedirectManagementInterface;

class WorldlineContinuationTest extends TestCase
{
    #[DataProvider('shopperTypes')]
    public function testTheOfficialCheckoutServiceIsCalledForTheOwningShopper(int $customerId): void
    {
        $code = Settings::HOSTED;
        $payment = $this->createStub(Payment::class);
        $payment->method('getMethod')->willReturn($code);
        $payment->method('setMethod')->willReturnSelf();

        $billing = $this->createStub(Address::class);
        $billing->method('getEmail')->willReturn('shopper@example.test');
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getStoreId', 'getPayment', 'getBillingAddress'])->getMock();
        $quote->expects(self::atLeastOnce())->method('getId')->willReturn(42);
        $quote->method('getStoreId')->willReturn(7);
        $quote->method('getPayment')->willReturn($payment);
        $quote->method('getBillingAddress')->willReturn($billing);
        $quote->setCustomerId($customerId);

        $settings = $this->createStub(Settings::class);
        $settings->method('available')->willReturn(true);
        $settings->method('production')->willReturn(false);
        $carts = $this->createStub(CartRepositoryInterface::class);
        $carts->method('getActive')->willReturn($quote);
        $carts->method('get')->willReturn($quote);
        $mutex = $this->createStub(CartMutexInterface::class);
        $mutex->method('execute')->willReturnCallback(static fn (int $id, callable $action): array => $action());
        $payments = $this->createStub(PaymentInterfaceFactory::class);
        $payments->method('create')->willReturn($payment);
        $masks = $this->createMock(QuoteIdToMaskedQuoteIdInterface::class);
        $masks->expects($customerId ? self::never() : self::once())->method('execute')->with(42)
            ->willReturn('guest-fixture-mask');

        $token = str_repeat('a', 32);
        $snapshot = ['approved cart fixture'];
        $hostedUrl = 'https://payment.preprod.direct.worldline-solutions.com/hostedcheckout/fixture';
        $handoff = $this->createMock(Handoff::class);
        $handoff->method('canStart')->willReturn(true);
        $handoff->method('snapshot')->willReturn($snapshot);
        $handoff->method('nonce')->willReturn($token);
        $handoff->expects(self::once())->method('record')->with($quote, $snapshot, $token, $hostedUrl, false);
        $handoff->expects(self::never())->method('recover');
        $service = $this->createMock(RedirectManagementInterface::class);
        if ($customerId) {
            $service->expects(self::once())->method('createRequest')->with(42, $payment)->willReturn($hostedUrl);
            $service->expects(self::never())->method('createGuestRequest');
        } else {
            $service->expects(self::once())->method('createGuestRequest')
                ->with('guest-fixture-mask', $payment, 'shopper@example.test')->willReturn($hostedUrl);
            $service->expects(self::never())->method('createRequest');
        }
        $optionalServices = $this->createMock(TMapFactory::class);
        $optionalServices->expects(self::never())->method('createSharedObjectsMap');
        $provider = new WorldlineContinuation(
            $settings, $handoff, $carts, $mutex, $payments, $masks, $service, $optionalServices
        );

        self::assertSame([
            'route' => 'kramkit_worldline/payment/continue',
            'params' => ['nonce' => $token],
        ], $provider->prepare($quote, $code));
    }

    public static function shopperTypes(): iterable
    {
        yield 'guest' => [0];
        yield 'signed in' => [19];
    }

    public function testOfficialConfigurationIsAppliedPerStoreAndExcludesVaultAndInlineWallets(): void
    {
        $configurations = [
            7 => [
                'payment/worldline_hosted_checkout/active' => '1',
                'payment/worldline_redirect_payment/active' => '1',
                'payment/worldline_redirect_payment_840/active' => '1',
                'payment/worldline_redirect_payment_302/active' => '1',
                'worldline_connection/connection/merchant_id' => 'fixture-merchant',
                'worldline_connection/connection/api_key' => 'fixture-key',
                'worldline_connection/connection/api_secret' => 'fixture-secret',
            ],
            9 => [
                'payment/worldline_hosted_checkout/active' => '1',
                'worldline_connection/connection/environment_mode' => '1',
                'worldline_connection/connection/merchant_id_prod' => 'fixture-merchant',
                'worldline_connection/connection/api_key_prod' => 'fixture-key',
                'worldline_connection/connection/api_secret_prod' => 'fixture-secret',
            ],
            10 => [
                'payment/worldline_hosted_checkout/active' => '1',
                'payment/worldline_hosted_checkout_vault/active' => '1',
                'worldline_connection/connection/merchant_id' => 'fixture-merchant',
                'worldline_connection/connection/api_key' => 'fixture-key',
                'worldline_connection/connection/api_secret' => 'fixture-secret',
            ],
        ];
        $config = $this->createStub(ScopeConfigInterface::class);
        $read = static function (string $path, string $scope, int $storeId) use ($configurations): ?string {
            self::assertSame(ScopeInterface::SCOPE_STORE, $scope);
            return $configurations[$storeId][$path] ?? null;
        };
        $config->method('getValue')->willReturnCallback($read);
        $config->method('isSetFlag')->willReturnCallback(
            static fn (string $path, string $scope, int $storeId): bool => (bool)$read($path, $scope, $storeId)
        );
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn(true);
        $settings = new Settings($config, $modules);

        self::assertTrue($settings->available(Settings::HOSTED, 7));
        self::assertTrue($settings->available(Settings::HOSTED, 9));
        self::assertFalse($settings->available(Settings::HOSTED, 10));
        self::assertTrue($settings->available('worldline_redirect_payment_840', 7));
        self::assertFalse($settings->available('worldline_redirect_payment_302', 7));
        self::assertFalse($settings->available('worldline_redirect_payment_840', 9));
    }
}
