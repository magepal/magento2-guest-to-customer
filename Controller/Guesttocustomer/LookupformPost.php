<?php
/**
 * Copyright © MagePal LLC. All rights reserved.
 * See COPYING.txt for license details.
 * https://www.magepal.com | support@magepal.com
 */
namespace MagePal\GuestToCustomer\Controller\Guesttocustomer;

use Exception;
use Magento\Customer\Controller\AbstractAccount;
use Magento\Customer\Model\Session;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use MagePal\GuestToCustomer\Helper\Data;
use MagePal\GuestToCustomer\Model\ClaimLink;
use MagePal\GuestToCustomer\Model\EmailNotification;
use MagePal\GuestToCustomer\Model\OrderLink;
use Psr\Log\LoggerInterface;

class LookupformPost extends AbstractAccount
{
    /**
     * @var Data
     */
    protected $helperData;

    /**
     * @var Session
     */
    protected $session;

    /**
     * @var Validator
     */
    protected $formKeyValidator;

    /**
     * @var SearchCriteriaBuilder
     */
    protected $searchCriteriaBuilder;

    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * Maximum allowed claim attempts per hour.
     */
    const MAX_CLAIM_ATTEMPTS_PER_HOUR = 10;
    private CacheInterface $cache;
    private RemoteAddress $remoteAddress;

    /**
     * @var EmailNotification
     */
    private EmailNotification $emailNotification;

    /**
     * @var OrderLink
     */
    private OrderLink $orderLink;

    /**
     * @var ClaimLink
     */
    private ClaimLink $claimLink;

    /**
     * @var UrlInterface
     */
    private UrlInterface $urlBuilder;

    /**
     * @param Context $context
     * @param Session $customerSession
     * @param Data $helperData
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param OrderRepositoryInterface $orderRepository
     * @param Validator $formKeyValidator
     * @param StoreManagerInterface $storeManager
     * @param LoggerInterface $logger
     * @param CacheInterface $cache
     * @param RemoteAddress $remoteAddress
     * @param EmailNotification $emailNotification
     * @param ClaimLink $claimLink
     * @param OrderLink $orderLink
     * @param UrlInterface $urlBuilder
     */
    public function __construct(
        Context $context,
        Session $customerSession,
        Data $helperData,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        OrderRepositoryInterface $orderRepository,
        Validator $formKeyValidator,
        StoreManagerInterface $storeManager,
        LoggerInterface $logger,
        CacheInterface $cache,
        RemoteAddress $remoteAddress,
        EmailNotification $emailNotification,
        ClaimLink $claimLink,
        OrderLink $orderLink,
        UrlInterface $urlBuilder
    ) {
        $this->session = $customerSession;
        $this->helperData = $helperData;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->orderRepository = $orderRepository;
        $this->formKeyValidator = $formKeyValidator;
        $this->storeManager = $storeManager;
        $this->logger = $logger;
        $this->cache = $cache;
        $this->remoteAddress = $remoteAddress;
        $this->emailNotification = $emailNotification;
        $this->claimLink = $claimLink;
        $this->orderLink = $orderLink;
        $this->urlBuilder = $urlBuilder;

        parent::__construct($context);
    }

    /**
     * Customer login form page
     *
     * @return Redirect
     */
    public function execute()
    {
        $resultRedirect = $this->resultRedirectFactory->create();

        if (!$this->helperData->isEnabledCustomerDashboard() || !$this->session->isLoggedIn()) {
            $resultRedirect->setPath('customer/account/login');
            return $resultRedirect;
        }

        $validFormKey = $this->formKeyValidator->validate($this->getRequest());
        $incrementId = $this->sanitizeIncrementId($this->getRequest()->getPost('order_increment'));

        if ($validFormKey && $this->getRequest()->isPost() && $incrementId) {
            $customer = $this->session->getCustomerData();

            // Rate limiting: prevent brute-force order increment ID guessing
            if (!$this->isRateLimitOk($customer->getId())) {
                $this->messageManager->addErrorMessage(
                    __('Too many attempts. Please try again later.')
                );
                return $resultRedirect->setPath('*/*/lookupform');
            }

            $storeId = $this->storeManager->getStore()->getId();
            $searchCriteria = $this->searchCriteriaBuilder
                ->addFilter('increment_id', $incrementId, 'eq')
                ->addFilter('store_id', $storeId, 'eq')
                ->addFilter('customer_id', ['null' => true], 'null')
                ->create();

            $orderList = $this->orderRepository->getList($searchCriteria);
            $customerOrderLinked = false;

            if ($orderList->getTotalCount() === 1) {
                $order = current($orderList->getItems());
                $orderCreatedAt = strtotime((string)$order->getCreatedAt());
                $customerCreatedAt = strtotime((string)$customer->getCreatedAt());

                if ($orderCreatedAt !== false
                    && $customerCreatedAt !== false
                    && strcasecmp((string)$order->getCustomerEmail(), (string)$customer->getEmail()) === 0
                ) {
                    if ($customerCreatedAt < $orderCreatedAt) {
                        try {
                            $customerOrderLinked = $this->orderLink->addCustomerIdToOrder($customer, $order);
                        } catch (Exception $e) {
                            $this->logger->error(
                                'Failed to link guest order ' . $incrementId
                                . ' to customer ' . $customer->getId() . ': ' . $e->getMessage(),
                                ['exception' => $e]
                            );
                        }
                    } elseif ($orderCreatedAt < $customerCreatedAt && $order->getProtectCode()) {
                        try {
                            $claimToken = $this->claimLink->createToken($order, $customer);
                            $claimUrl = $this->urlBuilder->getUrl(
                                'customer/guesttocustomer/claim',
                                [
                                    '_scope' => (int)$order->getStoreId(),
                                    '_nosid' => true,
                                    '_query' => ['claim_token' => $claimToken]
                                ]
                            );
                            $this->emailNotification->sendClaimLink($order, $order->getStoreId(), $claimUrl);
                        } catch (Exception $e) {
                            $this->logger->error(
                                'Failed to send guest order claim link for order ' . $incrementId
                                . ': ' . $e->getMessage(),
                                ['exception' => $e]
                            );
                        }
                    }
                }
            }

            if ($customerOrderLinked) {
                $this->messageManager->addSuccessMessage(__('Order was successfully added to your account'));
            } else {
                $this->messageManager->addSuccessMessage(
                    __('If an eligible order is found, it will be linked to your account or a confirmation link will be sent to the order email address.')
                );
            }
        } else {
            $this->messageManager->addErrorMessage(__('We can\'t find the order.'));
        }

        return $resultRedirect->setPath('*/*/lookupform');
    }




    /**
     * Sanitize order increment ID input to prevent injection.
     *
     * @param  string|null $incrementId
     * @return string|null
     */
    private function sanitizeIncrementId($incrementId)
    {
        if ($incrementId === null) {
            return null;
        }
        // Strip non-alphanumeric characters except dash and dot (common in increment IDs)
        return preg_replace('/[^a-zA-Z0-9.\-_]/', '', (string)$incrementId);
    }

    /**
     * Check rate limiting for order claim attempts.
     *
     * @param  int $customerId
     * @return bool
     */
    private function isRateLimitOk(int $customerId)
    {
        // Include IP address in rate limit key to prevent bypass via multiple accounts
        $ip = $this->remoteAddress->getRemoteAddress() ?? 'unknown';
        $key = 'guesttocustomer_claim_attempts_' . $customerId . '_' . $ip;

        $attempts = (int)($this->cache->load($key) ?: 0);

        if ($attempts >= self::MAX_CLAIM_ATTEMPTS_PER_HOUR) {
            return false;
        }

        // Record this attempt with a 1-hour TTL
        $this->cache->save($attempts + 1, $key, [], 3600);

        return true;
    }

}
