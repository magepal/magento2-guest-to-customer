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
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use MagePal\GuestToCustomer\Helper\Data;
use MagePal\GuestToCustomer\Model\ClaimLink;

class Claim extends AbstractAccount implements HttpGetActionInterface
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
     * @var PageFactory
     */
    private $resultPageFactory;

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
     * @var UrlInterface
     */
    private $urlBuilder;

    /**
     * @param Context $context
     * @param Session $customerSession
     * @param Data $helperData
     * @param PageFactory $resultPageFactory
     * @param ClaimLink $claimLink
     * @param OrderRepositoryInterface $orderRepository
     * @param StoreManagerInterface $storeManager
     * @param UrlInterface $urlBuilder
     */
    public function __construct(
        Context $context,
        Session $customerSession,
        Data $helperData,
        PageFactory $resultPageFactory,
        ClaimLink $claimLink,
        OrderRepositoryInterface $orderRepository,
        StoreManagerInterface $storeManager,
        UrlInterface $urlBuilder
    ) {
        $this->customerSession = $customerSession;
        $this->helperData = $helperData;
        $this->resultPageFactory = $resultPageFactory;
        $this->claimLink = $claimLink;
        $this->orderRepository = $orderRepository;
        $this->storeManager = $storeManager;
        $this->urlBuilder = $urlBuilder;
        parent::__construct($context);
    }

    /**
     * Confirm a guest order claim from the order email address.
     *
     * @return Redirect|Page
     */
    public function execute()
    {
        $resultRedirect = $this->resultRedirectFactory->create();
        if (!$this->helperData->isEnabledCustomerDashboard()) {
            return $resultRedirect->setPath('customer/account');
        }

        if (!$this->customerSession->isLoggedIn()) {
            $this->customerSession->setBeforeAuthUrl($this->urlBuilder->getCurrentUrl());
            return $resultRedirect->setPath('customer/account/login');
        }

        $customer = $this->customerSession->getCustomerData();
        $payload = $this->claimLink->decodeToken((string)$this->getRequest()->getParam('claim_token'));
        if (!$payload || !$this->isPayloadForCustomer($payload, $customer)
            || !$this->claimLink->isNonceValid((string)$payload['nonce'])
        ) {
            $this->messageManager->addErrorMessage(__('We can\'t find the order.'));
            return $resultRedirect->setPath('customer/guesttocustomer/lookupform');
        }

        try {
            $order = $this->orderRepository->get((int)$payload['order_id']);
            if (!$this->isEligibleOrder($order, $payload, $customer)) {
                $this->messageManager->addErrorMessage(__('We can\'t find the order.'));
                return $resultRedirect->setPath('customer/guesttocustomer/lookupform');
            }
        } catch (Exception $exception) {
            $this->messageManager->addErrorMessage(__('We can\'t find the order.'));
            return $resultRedirect->setPath('customer/guesttocustomer/lookupform');
        }

        $resultPage = $this->resultPageFactory->create();
        $this->getResponse()->setHeader('Referrer-Policy', 'no-referrer', true);
        $this->getResponse()->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        $resultPage->getConfig()->getTitle()->set(__('Confirm Guest Order Claim'));
        return $resultPage;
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
