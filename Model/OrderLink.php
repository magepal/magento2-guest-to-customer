<?php
/**
 * Copyright © MagePal LLC. All rights reserved.
 * See COPYING.txt for license details.
 * https://www.magepal.com | support@magepal.com
 */

namespace MagePal\GuestToCustomer\Model;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use MagePal\GuestToCustomer\Helper\Data;

class OrderLink
{
    /**
     * @var OrderRepositoryInterface
     */
    private $orderRepository;

    /**
     * @var Data
     */
    private $helperData;

    /**
     * @var EmailNotification
     */
    private $emailNotification;

    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param Data $helperData
     * @param EmailNotification $emailNotification
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        Data $helperData,
        EmailNotification $emailNotification
    ) {
        $this->orderRepository = $orderRepository;
        $this->helperData = $helperData;
        $this->emailNotification = $emailNotification;
    }

    /**
     * Link an eligible guest order to a customer account.
     *
     * @param CustomerInterface $customer
     * @param OrderInterface $order
     * @return bool
     */
    public function addCustomerIdToOrder(CustomerInterface $customer, OrderInterface $order): bool
    {
        $freshOrder = $this->orderRepository->get((int)$order->getEntityId());
        if ($freshOrder->getCustomerId()
            || (int)$freshOrder->getEntityId() !== (int)$order->getEntityId()
            || (int)$freshOrder->getStoreId() !== (int)$order->getStoreId()
            || !hash_equals((string)$order->getProtectCode(), (string)$freshOrder->getProtectCode())
            || strcasecmp((string)$order->getCustomerEmail(), (string)$customer->getEmail()) !== 0
            || strcasecmp((string)$freshOrder->getCustomerEmail(), (string)$customer->getEmail()) !== 0
        ) {
            return false;
        }

        $this->helperData->setCustomerData($freshOrder, $customer);
        $comment = sprintf(
            __('Guest order converted by customer: %s (Customer ID: %s)'),
            $customer->getEmail(),
            $customer->getId()
        );
        $freshOrder->addStatusHistoryComment($comment);
        $this->orderRepository->save($freshOrder);
        $this->helperData->dispatchCustomerOrderLinkEvent(
            $customer->getId(),
            $freshOrder->getIncrementId(),
            $freshOrder->getEntityId()
        );
        $this->emailNotification->send($freshOrder, (int)$freshOrder->getStoreId());

        return true;
    }
}