<?php
/**
 * Copyright © MagePal LLC. All rights reserved.
 * See COPYING.txt for license details.
 * https://www.magepal.com | support@magepal.com
 */

namespace MagePal\GuestToCustomer\Model;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Throwable;

class ClaimLink
{
    const TOKEN_TTL = 1800;
    const CACHE_PREFIX = 'magepal_guest_to_customer_claim_';

    /**
     * @var CacheInterface
     */
    private $cache;

    /**
     * @var EncryptorInterface
     */
    private $encryptor;

    /**
     * @var LockManagerInterface
     */
    private $lockManager;

    /**
     * @param CacheInterface $cache
     * @param EncryptorInterface $encryptor
     * @param LockManagerInterface $lockManager
     */
    public function __construct(
        CacheInterface $cache,
        EncryptorInterface $encryptor,
        LockManagerInterface $lockManager
    ) {
        $this->cache = $cache;
        $this->encryptor = $encryptor;
        $this->lockManager = $lockManager;
    }

    /**
     * Create an encrypted, expiring claim token and record its one-time nonce.
     *
     * @param OrderInterface $order
     * @param CustomerInterface $customer
     * @return string
     */
    public function createToken(OrderInterface $order, CustomerInterface $customer): string
    {
        if (!$order->getEntityId() || !$order->getStoreId() || !$order->getProtectCode() || !$customer->getId()) {
            throw new \InvalidArgumentException('Cannot create a claim token for an incomplete order or customer.');
        }

        $nonce = bin2hex(random_bytes(32));
        $payload = json_encode(
            [
                'order_id' => (int)$order->getEntityId(),
                'store_id' => (int)$order->getStoreId(),
                'customer_id' => (int)$customer->getId(),
                'email' => strtolower((string)$customer->getEmail()),
                'protect_code' => (string)$order->getProtectCode(),
                'nonce' => $nonce,
                'expires_at' => time() + self::TOKEN_TTL
            ],
            JSON_THROW_ON_ERROR
        );

        $token = rtrim(strtr(base64_encode($this->encryptor->encrypt($payload)), '+/', '-_'), '=');
        if (!$this->cache->save('1', $this->getCacheKey($nonce), [], self::TOKEN_TTL)) {
            throw new \RuntimeException('Unable to persist the one-time guest order claim token.');
        }

        return $token;
    }

    /**
     * Decrypt and validate the token payload without consuming its nonce.
     *
     * @param string $token
     * @return array|null
     */
    public function decodeToken(string $token): ?array
    {
        if ($token === '' || strlen($token) > 4096 || !preg_match('/^[A-Za-z0-9_-]+$/', $token)) {
            return null;
        }

        $encoded = strtr($token, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $encrypted = base64_decode($encoded, true);
        if ($encrypted === false) {
            return null;
        }

        try {
            $payload = json_decode($this->encryptor->decrypt($encrypted), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $exception) {
            return null;
        }

        if (!is_array($payload)
            || empty($payload['order_id'])
            || empty($payload['store_id'])
            || empty($payload['customer_id'])
            || empty($payload['email'])
            || empty($payload['protect_code'])
            || empty($payload['nonce'])
            || !preg_match('/^[a-f0-9]{64}$/', (string)$payload['nonce'])
            || !isset($payload['expires_at'])
            || (int)$payload['expires_at'] <= time()
        ) {
            return null;
        }

        return $payload;
    }

    /**
     * Check whether a claim token has not already been consumed.
     *
     * @param string $nonce
     * @return bool
     */
    public function isNonceValid(string $nonce): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $nonce)
            && $this->cache->load($this->getCacheKey($nonce)) === '1';
    }

    /**
     * Consume a claim token nonce after a successful ownership check.
     *
     * @param string $nonce
     * @return bool
     */
    public function consumeNonce(string $nonce): bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $nonce)) {
            return false;
        }

        $lockName = $this->getCacheKey($nonce);
        if (!$this->lockManager->lock($lockName, 0)) {
            return false;
        }

        try {
            if (!$this->isNonceValid($nonce)) {
                return false;
            }

            return $this->cache->remove($lockName);
        } finally {
            $this->lockManager->unlock($lockName);
        }
    }

    /**
     * @param string $nonce
     * @return string
     */
    private function getCacheKey(string $nonce): string
    {
        return self::CACHE_PREFIX . hash('sha256', $nonce);
    }
}