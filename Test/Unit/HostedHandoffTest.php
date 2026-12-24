<?php
declare(strict_types=1);

namespace KramKit\CheckoutWorldline\Test\Unit;

use KramKit\CheckoutWorldline\Model\Handoff;
use KramKit\CheckoutWorldline\Model\HostedUrl;
use KramKit\CheckoutWorldline\Model\Settings;
use Magento\Checkout\Model\Session;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\Math\Random;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\Quote\Payment;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Worldline\PaymentCore\Model\QuoteRestoration;

class HostedHandoffTest extends TestCase
{
    private const URL = 'https://payment.direct.ecom.preprod.worldline-solutions.com/hostedcheckout/PaymentMethods/Selection/fixture';
    private const NONCE = '0123456789abcdef0123456789abcdef';

    #[DataProvider('destinations')]
    public function testRedirectDestinationsAreRestrictedToTheConfiguredWorldlineEnvironment(
        string $url,
        bool $production,
        bool $allowed
    ): void {
        self::assertSame($allowed, (new HostedUrl())->isAllowed($url, $production));
    }

    public static function destinations(): iterable
    {
        yield 'test' => [self::URL, false, true];
        yield 'native test host' => [
            'https://payment.preprod.direct.worldline-solutions.com/hostedcheckout/reference', false, true,
        ];
        yield 'test URL in production' => [self::URL, true, false];
        yield 'production' => [
            'https://payment.direct.ecom.worldline-solutions.com/hostedcheckout/reference', true, true,
        ];
        yield 'third-party URL' => ['https://example.test/hostedcheckout/reference', false, false];
        yield 'deceptive subdomain' => [
            'https://payment.preprod.direct.worldline-solutions.com.example.test/hostedcheckout/reference', false, false,
        ];
        yield 'HTTP' => [str_replace('https:', 'http:', self::URL), false, false];
        yield 'userinfo' => [str_replace('https://', 'https://userinfo@', self::URL), false, false];
        yield 'unexpected port' => [str_replace('.com/', '.com:8080/', self::URL), false, false];
        yield 'non-payment path' => [str_replace('/hostedcheckout/', '/', self::URL), false, false];
        yield 'newline' => [self::URL . '%0a', false, false];
    }

    public function testOnlyTheMatchingNonceInTheOwningSessionCanReleaseAnIssuedUrlOnce(): void
    {
        $grant = [];
        $customer = 19;
        [$handoff, $quote] = $this->handoff($grant, $customer);
        $handoff->record($quote, $handoff->snapshot($quote), self::NONCE, self::URL, false);

        self::assertNull($handoff->consume(str_repeat('f', 32)));
        self::assertSame(self::URL, $handoff->consume(self::NONCE));
        self::assertNull($handoff->consume(self::NONCE));
    }

    public function testChangingCustomerClosesHandoff(): void
    {
        $grant = [];
        $customer = 19;
        [$handoff, $quote] = $this->handoff($grant, $customer);
        $handoff->record($quote, $handoff->snapshot($quote), self::NONCE, self::URL, false);
        $customer = 20;

        self::assertNull($handoff->consume(self::NONCE));
        self::assertSame([], $grant);
    }

    public function testExpiredGrantRecoversTheUnreleasedCartThroughWorldline(): void
    {
        $grant = [];
        $customer = 19;
        [$handoff, $quote] = $this->handoff($grant, $customer, recover: true);
        $handoff->record($quote, $handoff->snapshot($quote), self::NONCE, self::URL, false);
        $grant['expires'] = time() - 1;

        self::assertNull($handoff->consume(self::NONCE));
        self::assertSame([], $grant);
    }

    public function testChangedCartRejectsThePreparedPaymentAmount(): void
    {
        $grant = [];
        $customer = 19;
        [$handoff, $quote] = $this->handoff($grant, $customer, recover: true);
        $handoff->record($quote, $handoff->snapshot($quote), self::NONCE, self::URL, false);
        $quote->setGrandTotal(30.00);

        self::assertNull($handoff->consume(self::NONCE));
    }

    private function handoff(array &$grant, int &$customerId, bool $recover = false): array
    {
        $checkout = $this->createStub(Session::class);
        $checkout->method('getData')->willReturnCallback(static function () use (&$grant): array {
            return $grant;
        });
        $checkout->method('__call')->willReturnCallback(static function (string $method, array $args) use (&$grant) {
            switch ($method) {
                case 'getWlQuoteRecoveryId':
                    return 100;
                case 'setData':
                    $grant = $args[1];
                    return null;
                case 'unsetData':
                    $grant = [];
                    return null;
                default:
                    throw new \RuntimeException("Unexpected session call $method");
            }
        });

        $customer = $this->createStub(CustomerSession::class);
        $customer->method('getCustomerId')->willReturnCallback(static function () use (&$customerId): int {
            return $customerId;
        });
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);

        $payment = $this->createStub(Payment::class);
        $payment->method('getMethod')->willReturn(Settings::HOSTED);
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getStoreId', 'getPayment', 'getShippingAddress', 'getAllItems', 'isVirtual'])
            ->getMock();
        $quote->method('getId')->willReturn(100);
        $quote->expects(self::atLeastOnce())->method('getStoreId')->willReturn(3);
        $quote->method('getPayment')->willReturn($payment);
        $quote->method('getShippingAddress')->willReturn($this->createStub(Address::class));
        $quote->method('getAllItems')->willReturn([]);
        $quote->method('isVirtual')->willReturn(false);
        $quote->setCustomerId(19)->setReservedOrderId('100000456')->setIsActive(false)->setGrandTotal(25.50);

        $carts = $this->createStub(CartRepositoryInterface::class);
        $carts->method('get')->willReturn($quote);
        $settings = $this->createStub(Settings::class);
        $settings->method('production')->willReturn(false);
        $settings->method('available')->willReturn(true);
        $restoration = $this->createMock(QuoteRestoration::class);
        $restoration->expects($recover ? self::once() : self::never())->method('shiftQuoteId');
        $restoration->expects($recover ? self::once() : self::never())->method('restoreQuote');

        return [
            new Handoff($checkout, $customer, $stores, $carts, new Random(), $settings, new HostedUrl(), $restoration),
            $quote,
        ];
    }
}
