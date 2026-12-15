<?php
/**
 * Copyright © MagePal LLC. All rights reserved.
 * See COPYING.txt for license details.
 * https://www.magepal.com | support@magepal.com
 **/

namespace MagePal\GuestToCustomer\Controller\Adminhtml\Customer;

use Exception;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth\Session;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderCustomerManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use MagePal\GuestToCustomer\Helper\Data;
use MagePal\GuestToCustomer\Model\EmailNotification;
use Psr\Log\LoggerInterface;

/**
 * Class Index
 *
 * @package MagePal\GuestToCustomer\Controller\Adminhtml\Customer
 */
class Index extends Action
{
    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var CustomerRepositoryInterface
     */
    protected $customerRepository;

    /**
     * @var OrderCustomerManagementInterface
     */
    protected $orderCustomerService;

    /**
     * @var JsonFactory
     */
    protected $resultJsonFactory;

    /**
     * @var Data
     */
    protected $helperData;

    /**
     * @var Session
     */
    private $authSession;

    /**
     * @var Emulation
     */
    private $emulation;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /*
     * @var LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var EmailNotification
     */
    private EmailNotification $emailNotification;

    /**
     * Index constructor.
     *
     * @param Context                          $context
     * @param OrderRepositoryInterface         $orderRepository
     * @param CustomerRepositoryInterface      $customerRepository
     * @param OrderCustomerManagementInterface $orderCustomerService
     * @param JsonFactory                      $resultJsonFactory
     * @param Session                          $authSession
     * @param Data                             $helperData
     * @param EmailNotification                $emailNotification
     */
    public function __construct(
        Context $context,
        OrderRepositoryInterface $orderRepository,
        CustomerRepositoryInterface $customerRepository,
        OrderCustomerManagementInterface $orderCustomerService,
        JsonFactory $resultJsonFactory,
        Session $authSession,
        Data $helperData,
        StoreManagerInterface $storeManager,
        Emulation $emulation,
        LoggerInterface $logger,
        EmailNotification $emailNotification
    ) {
        parent::__construct($context);

        $this->orderRepository = $orderRepository;
        $this->orderCustomerService = $orderCustomerService;
        $this->resultJsonFactory = $resultJsonFactory;
        $this->customerRepository = $customerRepository;
        $this->authSession = $authSession;
        $this->helperData = $helperData;
        $this->emulation = $emulation;
        $this->storeManager = $storeManager;
        $this->logger = $logger;
        $this->emailNotification = $emailNotification;
    }

    /**
     * Index action
     *
     * @return Json
     */
    public function execute()
    {
        $request = $this->getRequest();
        $orderIdRaw = $request->getPost('order_id', null);
        $resultJson = $this->resultJsonFactory->create();

        // Validate order_id is a positive integer to prevent type-juggling and injection
        $orderId = filter_var($orderIdRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($orderId === false) {
            return $resultJson->setData($this->getMessage(true, 'Invalid order id.'));
        }

        try {
            /**
             * @var $order OrderInterface
            */
            $order = $this->orderRepository->get($orderId);
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            return $resultJson->setData($this->getMessage(true, 'Order not found.'));
        } catch (Exception $e) {
            // Log the real error internally; do not expose raw exception messages to the admin UI
            $this->messageManager->addError(__('Failed to load order. Please try again.'));
            $this->logger->critical(__('Guest to Customer failed to load order. Please try again. %1', $e->getMessage()));
            return $resultJson->setData($this->getMessage(true, 'Failed to load order.'));
        }

        if (!$order->getEntityId()) {
            return $resultJson->setData($this->getMessage(true, 'Invalid order id.'));
        }

        try {
            //get website id from order

            if ($this->isEmailAvailable($order->getCustomerEmail(), $order->getStore()->getWebsiteId())) {
                $this->emulation->startEnvironmentEmulation($order->getStoreId(), 'adminhtml');
                $customer = $this->orderCustomerService->create($orderId);
                $this->emulation->stopEnvironmentEmulation();
            } elseif ($this->helperData->isMergeIfCustomerAlreadyExists()) {
                $customer = $this->customerRepository->get($order->getCustomerEmail());
            } else {
                return $resultJson->setData(
                    $this->getMessage(true, 'This operation cannot be completed because a customer account already exists.')
                );
            }

            $this->helperData->setCustomerData($order, $customer);

            $comment = sprintf(
                __("Guest order converted by admin user: %s"),
                $this->authSession->getUser()->getUserName()
            );

            $order->addStatusHistoryComment($comment);

            $this->orderRepository->save($order);

            $this->helperData->dispatchCustomerOrderLinkEvent(
                $customer->getId(),
                $order->getIncrementId(),
                $order->getId()
            );

            // Send notification email to the order's email address if enabled
            if ($this->helperData->isEnabledEmailNotification()) {
                $this->emailNotification->send($order, $order->getStoreId());
            }

            $this->messageManager->addSuccessMessage(__('Order was successfully converted.'));

            return $resultJson->setData($this->getMessage(false, 'Order was successfully converted.'));
        } catch (Exception $e) {
            // Log the real error internally; do not expose raw exception messages to the admin UI
            $this->messageManager->addError(__('Order conversion failed: Please try again'));
            $this->logger->critical(__('Guest to Customer conversion failed. Please try again. %1', $e->getMessage()));
            return $resultJson->setData($this->getMessage(true, 'Order conversion failed.'));
        }
    }

    /**
     * @inheritdoc
     *
     * @param  string   $customerEmail
     * @param  int|null $websiteId
     * @return bool
     * @throws LocalizedException
     */
    public function isEmailAvailable($customerEmail, $websiteId = null)
    {
        try {
            if ($websiteId === null) {
                $websiteId = $this->storeManager->getStore()->getWebsiteId();
            }
            $this->customerRepository->get($customerEmail, $websiteId);
            return false;
        } catch (NoSuchEntityException $e) {
            return true;
        }
    }

    /**
     * Is the user allowed to view the blog post grid.
     *
     * @return bool
     */
    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed('MagePal_GuestToCustomer::guesttocustomer');
    }

    /**
     * @param  $hasError
     * @param  $message
     * @return array
     */
    protected function getMessage($hasError, $message)
    {
        return [
            'error' => $hasError,
            'message' => __($message)
        ];
    }
}
