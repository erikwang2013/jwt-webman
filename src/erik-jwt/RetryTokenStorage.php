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

class RetryTokenStorage implements TokenStorageInterface, AtomicTokenStorageInterface
{
    private $storage;
    private $maxRetries;
    private $retryDelay;

    public function __construct(
        TokenStorageInterface $storage, 
        int $maxRetries = 3, 
        int $retryDelay = 100
    ) {
        $this->storage = $storage;
        $this->maxRetries = $maxRetries;
        // 负数传给 usleep() 在 PHP 8 抛 ValueError，配置写错时退回不等待重试
        $this->retryDelay = max(0, $retryDelay);
    }

    public function blacklist(string $jti, int $expireTime): bool
    {
        return $this->retry(function () use ($jti, $expireTime) {
            return $this->storage->blacklist($jti, $expireTime);
        }, 'blacklist');
    }

    public function isBlacklisted(string $jti): bool
    {
        return $this->retry(function () use ($jti) {
            return $this->storage->isBlacklisted($jti);
        }, 'isBlacklisted');
    }

    public function claim(string $jti, int $expireTime): bool
    {
        // 内置存储支持原子领取；自定义存储退化为旧的先查后写（并发下不保证一次性）
        if ($this->storage instanceof AtomicTokenStorageInterface) {
            return $this->retry(function () use ($jti, $expireTime) {
                return $this->storage->claim($jti, $expireTime);
            }, 'claim');
        }

        return $this->retry(function () use ($jti, $expireTime) {
            if ($this->storage->isBlacklisted($jti)) {
                return false;
            }
            return $this->storage->blacklist($jti, $expireTime);
        }, 'claim');
    }

    public function cleanup(): bool
    {
        return $this->retry(function () {
            return $this->storage->cleanup();
        }, 'cleanup');
    }

    private function retry(callable $operation, string $operationName)
    {
        $lastException = null;
        
        for ($attempt = 1; $attempt <= $this->maxRetries; $attempt++) {
            try {
                return $operation();
            } catch (JWTException $e) {
                $lastException = $e;

                if ($e->getCode() === JWTException::CONFIG_ERROR) {
                    break;
                }

                if ($attempt === $this->maxRetries) {
                    break;
                }

                usleep($this->retryDelay * 1000);
            } catch (\Throwable $e) {
                $lastException = new JWTException($e->getMessage(), JWTException::STORAGE_ERROR, $e);

                if ($attempt === $this->maxRetries) {
                    break;
                }

                usleep($this->retryDelay * 1000);
            }
        }
        
        $message = "Operation {$operationName} failed after {$this->maxRetries} attempts";
        if ($lastException !== null) {
            $message .= ': ' . $lastException->getMessage();
        }
        throw JWTException::storageError($message);
    }
}