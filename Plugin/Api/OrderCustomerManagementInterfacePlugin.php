<?php
/**
 * Copyright © MagePal LLC. All rights reserved.
 * See COPYING.txt for license details.
 * https://www.magepal.com | support@magepal.com
 */

namespace MagePal\GuestToCustomer\Plugin\Api;

use Magento\Sales\Api\OrderCustomerManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use MagePal\GuestToCustomer\Helper\Data;
use Psr\Log\LoggerInterface;

class OrderCustomerManagementInterfacePlugin
{
    /**
     * @var Data
     */
    protected $helperData;

    /**
     * @var OrderRepositoryInterface
     */
    protected $orderRepository;

    /**
     * @var LoggerInterface
     */
    private  $logger;

    /**
     * OrderCustomerManagementInterfacePlugin constructor.
     *
     * @param Data                     $helperData
     * @param OrderRepositoryInterface $orderRepository
     */
    public function __construct(
        Data $helperData,
        OrderRepositoryInterface $orderRepository,
        LoggerInterface $logger
    ) {
        $this->helperData = $helperData;
        $this->orderRepository = $orderRepository;
        $this->logger = $logger;
    }

    /**
     * @param  OrderCustomerManagementInterface $subject
     * @param  callable                         $proceed
     * @param  int                              $orderId Order entity ID
     * @return mixed
     */
    public function aroundCreate(
        OrderCustomerManagementInterface $subject,
        callable $proceed,
        $orderId
    ) {
        $customer = $proceed($orderId);

        if ($customer && $customer->getId()) {
            try {
                $order = $this->orderRepository->get($orderId);
                $this->helperData->dispatchCustomerOrderLinkEvent(
                    $customer->getId(),
                    $order->getIncrementId(),
                    $order->getId()
                );
            } catch (\Exception $e) {
                $this->logger->info($e);
            }
        }

        return $customer;
    }
}
