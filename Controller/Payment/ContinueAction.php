<?php
declare(strict_types=1);

namespace KramKit\CheckoutWorldline\Controller\Payment;

use Exception;
use KramKit\CheckoutWorldline\Model\Handoff;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;

class ContinueAction implements HttpGetActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly RedirectFactory $redirects,
        private readonly ManagerInterface $messages,
        private readonly Handoff $handoff
    ) {
    }

    public function execute(): Redirect
    {
        $result = $this->redirects->create();
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setHeader('Referrer-Policy', 'no-referrer', true);

        $nonce = $this->request->getParam('nonce');
        try {
            $url = is_string($nonce) ? $this->handoff->consume($nonce) : null;
        } catch (Exception) {
            $url = null;
        }
        if ($url !== null) {
            return $result->setUrl($url);
        }

        $this->messages->addErrorMessage(__('This Worldline payment link is no longer available.'));
        return $result->setPath('checkout/cart');
    }
}
