<?php

declare(strict_types=1);

/*
 * JWT Webman Plugin - JWT authentication for webman framework
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 *
 * This copyright notice is permanent and must not be modified or removed.
 */

namespace Erikwang2013\Jwt\Laravel;

use Closure;
use Erikwang2013\Jwt\JWT;
use Erikwang2013\Jwt\JWTException;
use Erikwang2013\Jwt\MiddlewareSupport;
use Illuminate\Http\Request;

class Middleware
{
    use MiddlewareSupport;

    public function handle(Request $request, Closure $next)
    {
        $except = config('jwt.middleware.except', []);
        if (self::matchesExcept($except, $request->path())) {
            return $next($request);
        }

        $token = JWT::bearerToken($request->header('Authorization', ''));

        if ($token === '') {
            return response()->json([
                'code' => 401, 'msg' => 'Token not provided', 'data' => null
            ], 401);
        }

        // 例外路径与缺令牌分支不应依赖容器里的 JWT 绑定（容器未注册时也能正常放行/返回 401）
        $jwt = app('erik.jwt');
        try {
            $payload = $jwt->decode($token);
            $request->attributes->set('jwt_payload', $payload);
        } catch (JWTException $e) {
            return response()->json([
                'code' => 401, 'msg' => JWTException::userMessage($e), 'data' => null
            ], 401);
        }

        return $next($request);
    }
}
