<?php

declare(strict_types=1);

/*
 * JWT Webman Plugin - JWT authentication for webman framework
 * Copyright (c) 2026 erik
 * Author: erik <erik@erik.xyz> (https://erik.xyz)
 *
 * This copyright notice is permanent and must not be modified or removed.
 */

namespace Erikwang2013\Jwt;

use Memcached;
use Exception;

class MemcachedTokenStorage implements TokenStorageInterface, AtomicTokenStorageInterface
{
    private $memcached;
    private $prefix;

    public function __construct(Memcached $memcached, string $prefix = 'jwt_blacklist:')
    {
        $this->memcached = $memcached;
        $this->prefix = $prefix;
    }

    public function blacklist(string $jti, int $expireTime): bool
    {
        try {
            $now = time();
            $ttl = $expireTime - $now;

            if ($ttl <= 0) {
                return true;
            }

            // Memcached treats TTLs over 30 days as absolute Unix timestamps
            if ($ttl > 2592000) {
                $ttl += $now;
            }

            $key = $this->key($jti);
            $result = $this->memcached->set($key, '1', $ttl);
            if ($result === false || $this->memcached->getResultCode() !== \Memcached::RES_SUCCESS) {
                throw JWTException::storageError('Memcached error: ' . $this->memcached->getResultMessage());
            }
            return true;
        } catch (JWTException $e) {
            throw $e;
        } catch (Exception $e) {
            throw JWTException::storageError('Memcached operation failed: ' . $e->getMessage());
        }
    }

    /**
     * 原子领取：Memcached::add() 仅在键不存在时写入。
     */
    public function claim(string $jti, int $expireTime): bool
    {
        $now = time();
        $ttl = $expireTime - $now;
        if ($ttl <= 0) {
            return false;
        }

        // Memcached treats TTLs over 30 days as absolute Unix timestamps
        if ($ttl > 2592000) {
            $ttl += $now;
        }

        try {
            $key = $this->key($jti);
            if ($this->memcached->add($key, '1', $ttl)) {
                return true;
            }

            $code = $this->memcached->getResultCode();
            if ($code === \Memcached::RES_DATA_EXISTS || $code === \Memcached::RES_NOTSTORED) {
                return false;
            }

            throw JWTException::storageError('Memcached error: ' . $this->memcached->getResultMessage());
        } catch (JWTException $e) {
            throw $e;
        } catch (Exception $e) {
            throw JWTException::storageError('Memcached operation failed: ' . $e->getMessage());
        }
    }

    public function isBlacklisted(string $jti): bool
    {
        try {
            $key = $this->key($jti);
            $result = $this->memcached->get($key);
            if ($this->memcached->getResultCode() === \Memcached::RES_NOTFOUND) {
                return false;
            }
            if ($this->memcached->getResultCode() !== \Memcached::RES_SUCCESS) {
                throw JWTException::storageError('Memcached error: ' . $this->memcached->getResultMessage());
            }
            return $result !== false;
        } catch (JWTException $e) {
            throw $e;
        } catch (Exception $e) {
            throw JWTException::storageError('Memcached operation failed: ' . $e->getMessage());
        }
    }

    public function cleanup(): bool
    {
        // Memcached会自动过期，不需要手动清理
        return true;
    }

    /**
     * 缓存键：十六进制 jti（本库签发的都是）原样使用，其他格式（如迁移过来的 UUID）
     * 取 sha256 —— Memcached 的键不允许空格与控制字符。
     */
    private function key(string $jti): string
    {
        return $this->prefix . (ctype_xdigit($jti) ? $jti : hash('sha256', $jti));
    }
}