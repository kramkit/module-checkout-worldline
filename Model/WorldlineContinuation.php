<?php
declare(strict_types=1);

namespace KramKit\CheckoutWorldline\Model;

use Exception;
use KramKit\Checkout\Api\CartEligibilityInterface;
use KramKit\Checkout\Api\PreOrderHandoffInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\TMapFactory;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\PaymentInterfaceFactory;
use Magento\Quote\Model\CartMutexInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteIdToMaskedQuoteIdInterface;
use Worldline\HostedCheckout\Api\RedirectManagementInterface;
use Worldline\PaymentCore\Api\WebApi\Checkout\BaseCreatePaymentManagementInterface;

class WorldlineContinuation implements PreOrderHandoffInterface, CartEligibilityInterface
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Handoff $handoff,
        private readonly CartRepositoryInterface $carts,
        private readonly CartMutexInterface $cartMutex,
        private readonly PaymentInterfaceFactory $payments,
        private readonly QuoteIdToMaskedQuoteIdInterface $masks,
        private readonly RedirectManagementInterface $hosted,
        private readonly TMapFactory $optionalServices
    ) {
    }

    public function labels(): array
    {
        return $this->settings->labels();
    }

    public function available(string $code, int $storeId): bool
    {
        return $this->settings->available($code, $storeId);
    }

    public function supports(Quote $quote, string $code): bool
    {
        return !$quote->getPayment()->getAdditionalInformation('public_hash')
            && !$quote->getPayment()->getAdditionalInformation('is_active_payment_token_enabler');
    }

    public function prepare(Quote $quote, string $code): array
    {
        if (!$this->handoff->canStart($quote) || $quote->getPayment()->getMethod() !== $code
            || !$this->supports($quote, $code) || !$this->available($code, (int)$quote->getStoreId())) {
            throw new LocalizedException(__('This payment method is no longer available.'));
        }
        $id = (int)$quote->getId();
        $approved = $this->handoff->snapshot($quote);

        return $this->cartMutex->execute($id, function () use ($id, $approved, $code): array {
            /** @var Quote $cart */
            $cart = $this->carts->getActive($id);
            if (!$this->handoff->canStart($cart) || !$this->supports($cart, $code)
                || $approved !== $this->handoff->snapshot($cart)) {
                throw new LocalizedException(__('Your cart changed. Review it before starting payment.'));
            }

            try {
                $nonce = $this->handoff->nonce();
                if (!preg_match('/^[0-9a-f]{32}$/D', $nonce)) {
                    throw new LocalizedException(__('The payment reference is invalid.'));
                }
                $production = $this->settings->production((int)$cart->getStoreId());
                $service = $this->service($code);
                $payment = $this->payments->create()->setMethod($code);
                $url = $cart->getCustomerId()
                    ? $service->createRequest($id, $payment)
                    : $service->createGuestRequest(
                        $this->masks->execute($id),
                        $payment,
                        (string)$cart->getBillingAddress()->getEmail()
                    );
                $this->handoff->record($this->carts->get($id), $approved, $nonce, $url, $production);
            } catch (Exception) {
                $this->handoff->recover($this->carts->get($id));
                throw new LocalizedException(__('We could not start your Worldline payment. Please try again.'));
            }

            return ['route' => 'kramkit_worldline/payment/continue', 'params' => ['nonce' => $nonce]];
        });
    }

    private function service(string $code): BaseCreatePaymentManagementInterface
    {
        if ($code === Settings::HOSTED) {
            return $this->hosted;
        }

        // Resolve the official single-button service only when its optional module is enabled.
        return $this->optionalServices->createSharedObjectsMap([
            'type' => BaseCreatePaymentManagementInterface::class,
            'array' => ['redirect' => 'Worldline\RedirectPayment\Api\RedirectManagementInterface'],
        ])['redirect'];
    }
}
