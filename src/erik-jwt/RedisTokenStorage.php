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

class RedisTokenStorage implements TokenStorageInterface, AtomicTokenStorageInterface
{
    private $prefix;
    private $redisResolver;
    private $redis = null;

    public function __construct(callable $redisResolver, string $prefix = 'jwt_blacklist:')
    {
        $this->prefix = $prefix;
        $this->redisResolver = $redisResolver;
    }

    private function redis()
    {
        if ($this->redis !== null) {
            return $this->redis;
        }

        try {
            $redis = ($this->redisResolver)();
            $pong  = $redis->ping();
        } catch (\Throwable $e) {
            throw JWTException::storageError('Redis connection failed: ' . $e->getMessage());
        }

        if (!self::isPong($pong)) {
            throw JWTException::storageError('Redis connection failed: unexpected ping response');
        }

        return $this->redis = $redis;
    }

    /**
     * 不同客户端 ping 返回值不同：phpredis 为 true/'+PONG'，Predis 为 Status 对象（__toString 得 PONG），
     * yii2-redis 为 '+PONG'。
     */
    private static function isPong($pong): bool
    {
        if ($pong === true) {
            return true;
        }
        if (is_object($pong) && method_exists($pong, '__toString')) {
            $pong = (string) $pong;
        }
        return $pong === 'PONG' || $pong === '+PONG';
    }

    public function blacklist(string $jti, int $expireTime): bool
    {
        $now = time();
        $ttl = $expireTime - $now;
        if ($ttl <= 0) {
            return true;
        }

        try {
            $result = $this->redis()->setex($this->key($jti), $ttl, '1');
            // Predis / yii2-redis 成功时返回 '+OK' 或 Status 对象，phpredis 返回 true；
            // 只有 false/null 才算失败（严格 bool 返回类型下直接 return '+OK' 会 TypeError）
            if ($result === false || $result === null) {
                throw JWTException::storageError('Failed to blacklist token in Redis');
            }
            return true;
        } catch (\Throwable $e) {
            $this->redis = null;
            if ($e instanceof JWTException) {
                throw $e;
            }
            throw JWTException::storageError('Redis blacklist operation failed: ' . $e->getMessage());
        }
    }

    /**
     * 原子领取：SETNX 成功即赢得领取权，再补 TTL。
     *
     * 不用 SET NX EX 是为了兼容 phpredis / Predis / yii2-redis 的公共子集；
     * 万一 expire 失败，键会永久保留 —— 这是 fail-safe（令牌永久作废），不会放行。
     */
    public function claim(string $jti, int $expireTime): bool
    {
        $ttl = $expireTime - time();
        if ($ttl <= 0) {
            return false;
        }

        $key = $this->key($jti);
        try {
            if (!$this->redis()->setnx($key, '1')) {
                // phpredis 在超时/断链时 setnx 也返回 false，必须确认键真的存在，
                // 否则连接故障会被误报成"刷新令牌已使用"且跳过重试
                if (!$this->redis()->exists($key)) {
                    throw JWTException::storageError('Redis claim failed: no reply from server');
                }
                return false;
            }
            $this->redis()->expire($key, $ttl);
            return true;
        } catch (\Throwable $e) {
            $this->redis = null;
            if ($e instanceof JWTException) {
                throw $e;
            }
            throw JWTException::storageError('Redis claim operation failed: ' . $e->getMessage());
        }
    }

    public function isBlacklisted(string $jti): bool
    {
        try {
            $result = $this->redis()->exists($this->key($jti));
            // phpredis 在超时/链路错误时返回 false 而不是抛异常，(bool) 后与"0 个键"无法区分，
            // 会把已拉黑的令牌放行，且绕过 storage.fail_open 的 fail-closed 策略
            if ($result === false) {
                throw JWTException::storageError('Redis blacklist check failed: no reply from server');
            }

            return $result > 0;
        } catch (\Throwable $e) {
            $this->redis = null;
            if ($e instanceof JWTException) {
                throw $e;
            }
            throw JWTException::storageError('Redis blacklist check failed: ' . $e->getMessage());
        }
    }

    public function cleanup(): bool
    {
        // Redis会自动过期，不需要手动清理
        return true;
    }

    /**
     * 黑名单键：十六进制 jti（本库签发的都是）原样使用，其他格式（如迁移过来的 UUID）
     * 取 sha256，保证键安全且不改变已有键的命名。
     */
    private function key(string $jti): string
    {
        return $this->prefix . (ctype_xdigit($jti) ? $jti : hash('sha256', $jti));
    }

    public function isConnected(): bool
    {
        return $this->redis !== null;
    }

    public function reconnect(): bool
    {
        try {
            if ($this->redis !== null && method_exists($this->redis, 'close')) {
                $this->redis->close();
            }
            $this->redis = null;
            $redis = ($this->redisResolver)();
            $pong  = $redis->ping();
            if (!self::isPong($pong)) {
                return false;
            }
            $this->redis = $redis;
            return true;
        } catch (\Throwable $e) {
            $this->redis = null;
            throw JWTException::storageError('Redis reconnection failed: ' . $e->getMessage());
        }
    }
}
