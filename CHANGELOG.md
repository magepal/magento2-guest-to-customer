1.6.0
=============
* ##### Security Fixes:
    * Require email confirmation before a customer can link guest orders to their account
    * Add store_id filter to order lookup to prevent cross-website order hijacking
    * Add rate limiting (10 attempts per hour) with IP-based key to prevent brute-force order increment ID guessing
    * Reload order before saving to detect and prevent race conditions when concurrent claims occur
    * Use generic error messages for all order lookup failures to prevent order increment ID and ownership status enumeration
    * Remove raw exception messages from admin-facing error responses to prevent information disclosure
    * Verify downloadable link status before reassigning purchased records to prevent restoring access to expired or revoked links
    * Use AccountManagementInterface::isEmailConfirmed() (boolean) instead of getConfirmationStatus() (string/token) for reliable email confirmation checks
    * Sanitize order increment ID input by stripping non-alphanumeric characters
* ##### Breaking Changes:
    * `magepal_guest_to_customer_save` event: the `order_id` parameter now contains the order entity ID (database primary key) instead of the increment ID. The visible order number is available as `increment_id`. Third-party observers that read `order_id` expecting the visible order number must switch to `increment_id`.
* ##### Fixed bugs:
    * Add missing getIsHyva() and getBackUrl() methods to Block/Customer/LookupForm

1.5.2
=============
* ##### New Features:
    * Add Support for PHP 8.5 and Magento 2.4.9
    * Update form action URL in lookupform.phtml
    * Change post URL for customer lookup form
    * Remove getPageTitle method from LookupForm
    * Set page title for adding existing order

1.5.1
=============
* ##### New Features:
    * Add support for Magento 2.4.8 / PHP 8.4
    * Update company url to https
* ##### Fixed bugs:
    * Issue #18 - Convert to Customer to working anymore

1.5.0
=============
* ##### New Features:
    * Merge remote-tracking branch 'origin/master'
    * - Add support for PHP 8.3 - Add support for Magento 2.4.7 - Removed support for older version of Magento less than 2.4.0

1.4.0
=============
* ##### New Features:
    * Add Hyva support

1.3.2
=============
* ##### New Features:
    * Add Support for Magento 2.4.6 and PHP 8.2

1.3.1
=============
* ##### New Features:
    * Add PHP 8.1 Support
    * Merge remote-tracking branch 'origin/master'
* ##### Fixed bugs:
    * Fix typo in class path

1.3.0
=============
* ##### New Features:
    * Update composer.json
    * Update README.md
* ##### Fixed bugs:
    * Fix order validation issue

1.2.7
=============
* ##### New Features:
    * Add support for Magento 2.4.0

1.2.6
=============
* ##### New Features:
    * Add MagePal Core extension
    * Add translation to lookupform.phtml
* ##### Refactoring:
    * Code refactoring

1.2.5
=============
* ##### New Features:
    * Update composer.json
    * Add support for PHP 7.3
    * Added support for PHP 7.3
    * Create FUNDING.yml
    * Update README.md

1.2.4
=============
* ##### New Features:
    * Update composer.json
    * Add documentation
    * Allow configuration of customer details which will be auto-merged into guest order during conversion
    * Retrieve CustomerInterface instead of Customer model
    * Moved customer data setup logic to helper
    * Added helper method: setCustomerData()
    * Added order comment on succesful conversion
    * Remove unused check: "Email address already belongs to an existing customer."
    * Update full customer info when converting guest orders
    * Added admin support for assigning guest orders to customer accounts
    * Make compatible with magento/module-backend 101.0.*
* ##### Fixed bugs:
    * Fixed typo: isEnabledCustomerDashbard -> isEnabledCustomerDashboard
    * Bugfix: display appropriate error messages
    * Fixed typo: belong -> belongs
    * Fixed typo: getEmailAddress -> getCustomerEmail

1.2.3
=============
* ##### Refactoring:
    * Add composer support for Magento 2.3.x / code cleanup

1.2.2
=============
* ##### New Features:
    * Add i18n
* ##### Fixed bugs:
    * Fix typo

1.2.1
=============
* ##### New Features:
    * Support for Magento 2.3 and PHP 7.2
* ##### Fixed bugs:
    * Issue #3 - Add support for downloadable products

1.2.0
=============
* ##### New Features:
    * Merge branch 'master' of github.com:magepal/magento2-guest-to-customer
    * Add support for M2.3.0
    * Update Index.php

1.1.4
=============
* ##### New Features:
    * Update README.md
* ##### Fixed bugs:
    * Fix issue with 'create an account' on success page
    * Fix typo

1.1.3
=============
* ##### New Features:
    * Add i18n and update copyright
    * Update composer.json
    * Update README.md

1.1.2
=============
* ##### New Features:
    * Update title
    * Merge branch 'master' of github.com:magepal/magento2-guest-to-customer
* ##### Fixed bugs:
    * Issue #2 - fix typo
    * Update dispatch event
* ##### Refactoring:
    * Update license

1.1.0
=============
* ##### New Features:
    * Update composer.json
    * Update README.md
    * Guest to Customer 1.1.0
