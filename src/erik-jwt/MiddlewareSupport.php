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

trait MiddlewareSupport
{
    public static function matchesExcept(array $except, string $path): bool
    {
        // Frameworks pass the path with or without a leading slash; compare both sides slash-normalized
        $path = trim($path, '/');
        foreach ($except as $pattern) {
            if (!is_string($pattern)) {
                continue;
            }
            // URL-style entries like "/api/login" match the slash-stripped request path.
            // D 让 $ 只匹配字符串末尾，避免 "login\n" 这类尾部换行路径被当成命中
            $pattern = trim($pattern, '/');
            // 转义定界符：片段里含 # 时 preg_match 会报 Unknown modifier 警告并静默失配
            $regex = '#^' . str_replace('#', '\#', $pattern) . '$#D';
            // 非法正则只发警告不抛异常，@ 抑制后统一走 error_log
            $matched = @preg_match($regex, $path);
            if ($matched === false) {
                error_log('JWT middleware: invalid except pattern "' . $pattern . '": ' . preg_last_error_msg());
            } elseif ($matched === 1) {
                return true;
            }
        }
        return false;
    }
}
