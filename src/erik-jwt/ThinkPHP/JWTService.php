<?php

declare(strict_types=1);

/*
 * JWT Webman Plugin - JWT authentication for webman framework
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 *
 * This copyright notice is permanent and must not be modified or removed.
 */

namespace Erikwang2013\Jwt\ThinkPHP;

use Erikwang2013\Jwt\JWTFactory;
use think\Service;

class JWTService extends Service
{
    public function register(): void
    {
        $this->commands([InstallCommand::class]);

        // 容器按参数名注入闭包参数，未类型化的 $app 会触发 "method param miss:app"，这里直接捕获
        $app = $this->app;
        $this->app->bind('erik.jwt', function () use ($app) {
            $config = $app->config->get('jwt', []);

            $connections = [];
            if (($config['storage']['type'] ?? '') === 'redis') {
                $connections['redis'] = fn() => \think\facade\Cache::store('redis')->handler();
            }
            if (($config['storage']['type'] ?? '') === 'database') {
                $connections['pdo'] = \think\facade\Db::connect()->getPdo();
            }
            if (($config['storage']['type'] ?? '') === 'memcached') {
                $connections['memcached'] = \think\facade\Cache::store('memcached')->handler();
            }

            return JWTFactory::createFromConfig($config, null, $connections);
        });
    }

    public function boot(): void
    {
        // ThinkPHP 8 没有 Middleware::alias()，路由中间件别名从 middleware.alias 配置解析
        $alias = array_merge(
            (array) $this->app->config->get('middleware.alias', []),
            ['jwt' => Middleware::class]
        );
        $this->app->config->set(['alias' => $alias], 'middleware');
    }
}
