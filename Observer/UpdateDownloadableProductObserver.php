<?php
/**
 * Copyright © MagePal LLC. All rights reserved.
 * See COPYING.txt for license details.
 * https://www.magepal.com | support@magepal.com
 */

namespace MagePal\GuestToCustomer\Observer;

use Exception;
use Magento\Downloadable\Model\Link\Purchased;
use Magento\Downloadable\Model\Link\PurchasedFactory;
use Magento\Downloadable\Model\Link\Purchased\Item as PurchasedItem;
use Magento\Downloadable\Model\ResourceModel\Link\Purchased as PurchasedResource;
use Magento\Framework\Event\Observer as EventObserver;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;

/**
 * Class UpdateDownloadableProductObserver
 *
 * @package MagePal\GuestToCustomer\Observer
 */
class UpdateDownloadableProductObserver implements ObserverInterface
{
    /**
     * @var PurchasedFactory
     */
    protected $purchasedFactory;

    /**
     * @var PurchasedResource
     */
    protected $purchasedResource;

    /**
     * @var LoggerInterface
     */
    protected $logger;

    /**
     * @param PurchasedFactory  $purchasedFactory
     * @param PurchasedResource $purchasedResource
     * @param LoggerInterface   $logger
     */
    public function __construct(
        PurchasedFactory $purchasedFactory,
        PurchasedResource $purchasedResource,
        LoggerInterface $logger
    ) {
        $this->purchasedFactory = $purchasedFactory;
        $this->purchasedResource = $purchasedResource;
        $this->logger = $logger;
    }

    /**
     * @param  EventObserver $observer
     * @throws Exception
     */
    public function execute(EventObserver $observer)
    {
        $incrementId = $observer->getEvent()->getIncrementId();
        $customerId = $observer->getEvent()->getCustomerId();

        try {
            if ($incrementId && $customerId) {
                /**
                 * @var Purchased $purchased
                */
                $purchased = $this->purchasedFactory->create();
                $this->purchasedResource->load(
                    $purchased,
                    $incrementId,
                    'order_increment_id'
                );

                if ($purchased->getId()) {
                    // Only reassign if at least one purchased item is in an available status.
                    // This prevents restoring access to expired or pending downloadable links.
                    $items = $purchased->getItems();
                    $hasAvailableItem = false;
                    foreach ($items as $item) {
                        /**
                         * @var PurchasedItem $item
                        */
                        if ($item->getStatus() === PurchasedItem::LINK_STATUS_AVAILABLE) {
                            $hasAvailableItem = true;
                            break;
                        }
                    }
                    if ($hasAvailableItem) {
                        $purchased->setCustomerId($customerId);
                        $this->purchasedResource->save($purchased);
                    }
                }
            }
        } catch (Exception $e) {
            $this->logger->critical(
                'Failed to reassign downloadable product for order ' . $incrementId
                . ' to customer ' . $customerId . ': ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }
}
