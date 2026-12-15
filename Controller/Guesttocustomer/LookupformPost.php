<?php
/**
 * Copyright © MagePal LLC. All rights reserved.
 * See COPYING.txt for license details.
 * https://www.magepal.com | support@magepal.com
 */
namespace MagePal\GuestToCustomer\Controller\Guesttocustomer;

use Exception;
use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Controller\AbstractAccount;
use Magento\Customer\Model\Session;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Action\Context;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\View\Result\Page;
use Magento\Framework\View\Result\PageFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Framework\App\CacheInterface;
use Psr\Log\LoggerInterface;
use MagePal\GuestToCustomer\Helper\Data;
use MagePal\GuestToCustomer\Model\EmailNotification;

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
     * @var PageFactory
     */
    protected $resultPageFactory;

    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var Validator
     */
    protected $formKeyValidator;

    /**
     * @var SearchCriteriaBuilder
     */
    protected $searchCriteriaBuilder;

    /**
     * @var StoreManagerInterface
     */
    protected $storeManager;

    /**
     * @var AccountManagementInterface
     */
    protected $accountManagement;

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
     * @param Context                    $context
     * @param Session                    $customerSession
     * @param PageFactory                $resultPageFactory
     * @param Data                       $helperData
     * @param OrderRepositoryInterface   $orderRepository
     * @param SearchCriteriaBuilder      $searchCriteriaBuilder
     * @param Validator                  $formKeyValidator
     * @param StoreManagerInterface      $storeManager
     * @param AccountManagementInterface $accountManagement
     * @param LoggerInterface            $logger
     * @param CacheInterface             $cache
     * @param RemoteAddress              $remoteAddress
     */
    public function __construct(
        Context $context,
        Session $customerSession,
        PageFactory $resultPageFactory,
        Data $helperData,
        OrderRepositoryInterface $orderRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        Validator $formKeyValidator,
        StoreManagerInterface $storeManager,
        AccountManagementInterface $accountManagement,
        LoggerInterface $logger,
        CacheInterface $cache,
        RemoteAddress $remoteAddress,
        EmailNotification $emailNotification
    ) {
        $this->resultPageFactory = $resultPageFactory;
        $this->session = $customerSession;
        $this->helperData = $helperData;
        $this->orderRepository = $orderRepository;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->formKeyValidator = $formKeyValidator;
        $this->storeManager = $storeManager;
        $this->accountManagement = $accountManagement;
        $this->logger = $logger;
        $this->cache = $cache;
        $this->remoteAddress = $remoteAddress;
        $this->emailNotification = $emailNotification;

        parent::__construct($context);
    }

    /**
     * Customer login form page
     *
     * @return Redirect|Page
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

            if ($orderList->getTotalCount() === 1) {
                $order = current($orderList->getItems());

                try {
                    $this->addCustomerIdToOrder($customer, $order);
                } catch (Exception $e) {
                    $this->logger->error(
                        'Failed to link guest order ' . $incrementId . ' to customer ' . $customer->getId() . ': ' . $e->getMessage(),
                        ['exception' => $e]
                    );
                    $this->messageManager->addErrorMessage(__('Unknown error please try again.'));
                }

            } else {
                // Generic error message to prevent order increment ID enumeration
                $this->messageManager->addErrorMessage(__('We can\'t find the order.'));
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

    /**
     * Link a guest order to the authenticated customer.
     *
     * @param CustomerInterface|false $customer
     * @param OrderInterface          $order
     */
    protected function addCustomerIdToOrder($customer, $order)
    {
        // Reload order to detect race conditions: another request may have claimed it already
        $freshOrder = $this->orderRepository->get($order->getId());
        if ($customer && !$freshOrder->getCustomerId()
            && strcasecmp($freshOrder->getCustomerEmail(), $customer->getEmail()) === 0
        ) {
            $this->helperData->setCustomerData($freshOrder, $customer);

            $comment = sprintf(
                __("Guest order converted by customer: %s (Customer ID: %s)"),
                $customer->getEmail(),
                $customer->getId()
            );

            $freshOrder->addStatusHistoryComment($comment);
            $this->orderRepository->save($freshOrder);

            $this->helperData->dispatchCustomerOrderLinkEvent(
                $customer->getId(),
                $freshOrder->getIncrementId(),
                $freshOrder->getId()
            );

            $this->emailNotification->send($order, $order->getStoreId());

            $this->messageManager->addSuccessMessage(__('Order was successfully added to your account'));
        } else {
            // Generic error message to prevent enumeration of order ownership status
            $this->messageManager->addErrorMessage(__('We can\'t find the order.'));
        }
    }
}
