<?php
/**
 * Copyright © MagePal LLC. All rights reserved.
 * See COPYING.txt for license details.
 * https://www.magepal.com | support@magepal.com
 */

namespace MagePal\GuestToCustomer\Controller\Guesttocustomer;

use Exception;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Controller\AbstractAccount;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use MagePal\GuestToCustomer\Helper\Data;
use MagePal\GuestToCustomer\Model\ClaimLink;
use MagePal\GuestToCustomer\Model\OrderLink;
use Psr\Log\LoggerInterface;

class ClaimPost extends AbstractAccount implements HttpPostActionInterface
{
    /**
     * @var Session
     */
    private $customerSession;

    /**
     * @var Data
     */
    private $helperData;

    /**
     * @var Validator
     */
    private $formKeyValidator;

    /**
     * @var ClaimLink
     */
    private $claimLink;

    /**
     * @var OrderRepositoryInterface
     */
    private $orderRepository;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var OrderLink
     */
    private $orderLink;

    /**
     * @var UrlInterface
     */
    private $urlBuilder;

    /**
     * @param Context $context
     * @param Session $customerSession
     * @param Data $helperData
     * @param Validator $formKeyValidator
     * @param ClaimLink $claimLink
     * @param OrderRepositoryInterface $orderRepository
     * @param StoreManagerInterface $storeManager
     * @param OrderLink $orderLink
     * @param LoggerInterface $logger
     * @param UrlInterface $urlBuilder
     */
    public function __construct(
        Context $context,
        Session $customerSession,
        Data $helperData,
        Validator $formKeyValidator,
        ClaimLink $claimLink,
        OrderRepositoryInterface $orderRepository,
        StoreManagerInterface $storeManager,
        OrderLink $orderLink,
        LoggerInterface $logger,
        UrlInterface $urlBuilder
    ) {
        $this->customerSession = $customerSession;
        $this->helperData = $helperData;
        $this->formKeyValidator = $formKeyValidator;
        $this->claimLink = $claimLink;
        $this->orderRepository = $orderRepository;
        $this->storeManager = $storeManager;
        $this->orderLink = $orderLink;
        $this->logger = $logger;
        $this->urlBuilder = $urlBuilder;
        parent::__construct($context);
    }

    /**
     * Complete a guest order claim after the customer confirms the claim form.
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        if (!$this->helperData->isEnabledCustomerDashboard()) {
            return $resultRedirect->setPath('customer/account');
        }

        $claimToken = (string)$this->getRequest()->getParam('claim_token');
        if (!$this->customerSession->isLoggedIn()) {
            if ($claimToken !== '') {
                $this->customerSession->setBeforeAuthUrl($this->urlBuilder->getUrl(
                    'customer/guesttocustomer/claim',
                    ['_nosid' => true, '_query' => ['claim_token' => $claimToken]]
                ));
            }
            return $resultRedirect->setPath('customer/account/login');
        }

        $customer = $this->customerSession->getCustomerData();
        $payload = $this->claimLink->decodeToken($claimToken);
        if (!$payload || !$this->isPayloadForCustomer($payload, $customer)
            || !$this->claimLink->isNonceValid((string)$payload['nonce'])
            || !$this->formKeyValidator->validate($this->getRequest())
        ) {
            $this->messageManager->addErrorMessage(__('We can\'t find the order.'));
            return $resultRedirect->setPath('customer/guesttocustomer/lookupform');
        }

        return $this->completeClaim($payload, $customer, $resultRedirect);
    }

    /**
     * Apply the order-to-customer link only after the confirmation form is submitted.
     *
     * @param array $payload
     * @param CustomerInterface $customer
     * @param Redirect $resultRedirect
     * @return Redirect
     */
    private function completeClaim(array $payload, CustomerInterface $customer, Redirect $resultRedirect): Redirect
    {
        try {
            $order = $this->orderRepository->get((int)$payload['order_id']);
            if (!$this->isEligibleOrder($order, $payload, $customer)
                || !$this->claimLink->consumeNonce((string)$payload['nonce'])
            ) {
                $this->messageManager->addErrorMessage(__('We can\'t find the order.'));
                return $resultRedirect->setPath('customer/guesttocustomer/lookupform');
            }

            // Reload after consuming the nonce so a stale claim cannot overwrite a linked order.
            $order = $this->orderRepository->get((int)$payload['order_id']);
            if (!$this->isEligibleOrder($order, $payload, $customer)) {
                $this->messageManager->addErrorMessage(__('We can\'t find the order.'));
                return $resultRedirect->setPath('customer/guesttocustomer/lookupform');
            }

            if (!$this->orderLink->addCustomerIdToOrder($customer, $order)) {
                $this->messageManager->addErrorMessage(__('We can\'t find the order.'));
                return $resultRedirect->setPath('customer/guesttocustomer/lookupform');
            }

            $this->messageManager->addSuccessMessage(__('Order was successfully added to your account'));
            return $resultRedirect->setPath('customer/account');
        } catch (Exception $exception) {
            $this->logger->error(
                'Failed to link guest order ' . (int)$payload['order_id']
                . ' to customer ' . $customer->getId() . ': ' . $exception->getMessage(),
                ['exception' => $exception]
            );
            $this->messageManager->addErrorMessage(__('We can\'t find the order.'));
            return $resultRedirect->setPath('customer/guesttocustomer/lookupform');
        }
    }

    /**
     * @param array $payload
     * @param CustomerInterface $customer
     * @return bool
     */
    private function isPayloadForCustomer(array $payload, CustomerInterface $customer): bool
    {
        return (int)$payload['customer_id'] === (int)$customer->getId()
            && hash_equals(strtolower((string)$customer->getEmail()), (string)$payload['email']);
    }

    /**
     * @param OrderInterface $order
     * @param array $payload
     * @param CustomerInterface $customer
     * @return bool
     */
    private function isEligibleOrder(
        OrderInterface $order,
        array $payload,
        CustomerInterface $customer
    ): bool {
        if ($order->getCustomerId()
            || (int)$order->getEntityId() !== (int)$payload['order_id']
            || (int)$order->getStoreId() !== (int)$payload['store_id']
            || strcasecmp((string)$order->getCustomerEmail(), (string)$customer->getEmail()) !== 0
            || !hash_equals((string)$order->getProtectCode(), (string)$payload['protect_code'])
        ) {
            return false;
        }

        return (int)$this->storeManager->getStore((int)$order->getStoreId())->getWebsiteId()
            === (int)$customer->getWebsiteId();
    }
}