<?php
/**
 * Copyright © MagePal LLC. All rights reserved.
 * See COPYING.txt for license details.
 * https://www.magepal.com | support@magepal.com
 */

namespace MagePal\GuestToCustomer\Block\Customer;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

class Claim extends Template
{
    /**
     * @var RequestInterface
     */
    private $request;

    /**
     * @param Context $context
     * @param RequestInterface $request
     * @param array $data
     */
    public function __construct(Context $context, RequestInterface $request, array $data = [])
    {
        $this->request = $request;
        parent::__construct($context, $data);
    }

    /**
     * @return string
     */
    public function getClaimToken(): string
    {
        return (string)$this->request->getParam('claim_token');
    }

    /**
     * @return string
     */
    public function getPostUrl(): string
    {
        return $this->getUrl('customer/guesttocustomer/claimPost');
    }
}