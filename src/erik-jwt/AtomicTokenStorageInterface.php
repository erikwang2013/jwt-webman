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

/**
 * 可选的黑名单存储能力：原子领取（claim）。
 *
 * 刷新令牌轮换必须在存储层「检查并写入」一步完成，否则并发提交同一枚
 * 刷新令牌时，两个请求都可能通过黑名单检查并各自换出新令牌。
 *
 * 内置的 file / redis / database / memcached 驱动都实现本接口；
 * 自定义存储未实现时，refresh() 会退回旧的先查后写行为（并发下不保证一次性）。
 */
interface AtomicTokenStorageInterface
{
    /**
     * 原子占用 jti：此前不存在则写入并返回 true；已存在（已拉黑/已使用）返回 false。
     *
     * $expireTime 是条目应保留到的 Unix 时间戳；已过期的 jti 直接返回 false。
     */
    public function claim(string $jti, int $expireTime): bool;
}
