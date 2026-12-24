<?php
/**
 * Copyright © MagePal LLC. All rights reserved.
 * See COPYING.txt for license details.
 * https://www.magepal.com | support@magepal.com
 */

namespace MagePal\GuestToCustomer\Model;

use Exception;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Translate\Inline\StateInterface;
use Magento\Sales\Api\Data\OrderInterface;
use MagePal\GuestToCustomer\Helper\Data;
use Psr\Log\LoggerInterface;

/**
 * Class EmailNotification
 * Sends a notification email to the order's email address when a guest order
 * is linked to a customer account.
 *
 * @package MagePal\GuestToCustomer\Model
 */
class EmailNotification
{
    /**
     * Default email template identifier for guest order linked notification.
     */
    const DEFAULT_EMAIL_TEMPLATE = 'guesttocustomer_email_notification_email_template';
    const CLAIM_EMAIL_TEMPLATE = 'guesttocustomer_email_notification_claim_template';

    /**
     * @var TransportBuilder
     */
    private $transportBuilder;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * @var Data
     */
    private $helperData;

    /**
     * @var StateInterface
     */
    private StateInterface $inlineTranslation;

    /**
     * EmailNotification constructor.
     *
     * @param TransportBuilder $transportBuilder
     * @param LoggerInterface  $logger
     * @param Data             $helperData
     * @param StateInterface   $inlineTranslation
     */
    public function __construct(
        TransportBuilder $transportBuilder,
        LoggerInterface $logger,
        Data $helperData,
        StateInterface $inlineTranslation
    ) {
        $this->transportBuilder = $transportBuilder;
        $this->logger = $logger;
        $this->helperData = $helperData;
        $this->inlineTranslation = $inlineTranslation;
    }

    /**
     * Send notification email to the order's email address.
     *
     * @param  OrderInterface $order
     * @param  int            $storeId
     * @return bool true if email was sent successfully, false otherwise
     */
    public function send(OrderInterface $order, int $storeId): bool
    {
        $this->inlineTranslation->suspend();

        try {
            $templateId = $this->helperData->getEmailTemplateId();
            if (empty($templateId)) {
                $templateId = self::DEFAULT_EMAIL_TEMPLATE;
            }
            $this->transportBuilder->setTemplateIdentifier($templateId);
            $this->transportBuilder->setTemplateOptions(
                [
                    'area' => \Magento\Framework\App\Area::AREA_FRONTEND,
                    'store' => $storeId
                ]
            );
            $this->transportBuilder->setTemplateVars(
                [
                    'order' => $order,
                    'order_id' => $order->getIncrementId(),
                    'customer_name' => $order->getCustomerName(),
                    'store' => $order->getStore()
                ]
            );
            $this->transportBuilder->setFromByScope(
                $this->helperData->getEmailIdentity(),
                $storeId
            );
            $this->transportBuilder->addTo(
                $order->getCustomerEmail(),
                $order->getCustomerName()
            );

            $transport = $this->transportBuilder->getTransport();
            $transport->sendMessage();

            return true;
        } catch (Exception $e) {
            $this->logger->error(
                'Failed to send guest order linked email for order ' . $order->getIncrementId()
                . ': ' . $e->getMessage(),
                ['exception' => $e]
            );
            return false;
        } finally {
            $this->inlineTranslation->resume();
        }
    }

    /**
     * Send the one-time order claim link to the address used for guest checkout.
     *
     * @param OrderInterface $order
     * @param int $storeId
     * @param string $claimUrl
     * @return bool
     */
    public function sendClaimLink(OrderInterface $order, int $storeId, string $claimUrl): bool
    {
        $this->inlineTranslation->suspend();

        try {
            $templateId = $this->helperData->getClaimEmailTemplateId();
            if (empty($templateId)) {
                $templateId = self::CLAIM_EMAIL_TEMPLATE;
            }
            $this->transportBuilder->setTemplateIdentifier($templateId);
            $this->transportBuilder->setTemplateOptions(
                [
                    'area' => \Magento\Framework\App\Area::AREA_FRONTEND,
                    'store' => $storeId
                ]
            );
            $this->transportBuilder->setTemplateVars(
                [
                    'order_id' => $order->getIncrementId(),
                    'claim_url' => $claimUrl,
                    'claim_expiration_minutes' => (int)(ClaimLink::TOKEN_TTL / 60),
                    'store' => $order->getStore()
                ]
            );
            $this->transportBuilder->setFromByScope(
                $this->helperData->getClaimEmailIdentity(),
                $storeId
            );
            $this->transportBuilder->addTo($order->getCustomerEmail(), $order->getCustomerName());

            $this->transportBuilder->getTransport()->sendMessage();
            return true;
        } catch (Exception $e) {
            $this->logger->error(
                'Failed to send guest order claim email for order ' . $order->getIncrementId()
                . ': ' . $e->getMessage(),
                ['exception' => $e]
            );
            return false;
        } finally {
            $this->inlineTranslation->resume();
        }
    }
}
