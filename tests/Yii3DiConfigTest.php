<?php
declare(strict_types=1);
namespace Erikwang2013\Jwt\Tests;
require_once __DIR__ . '/FrameworkStubs.php';
use Erikwang2013\Jwt\JWT;
use Erikwang2013\Jwt\JWTException;
use Erikwang2013\Jwt\Yii3\Middleware;
use PHPUnit\Framework\TestCase;

/**
 * Yii3 config/di.php 的容器装配闭包必须能真实执行。
 */
class Yii3DiConfigTest extends TestCase
{
    private const SECRET = 'this-is-a-very-secure-secret-key-for-testing-256bits';

    private $tempDir;

    protected function setUp(): void
    {
        jwt_fw_reset();
        $this->tempDir = sys_get_temp_dir() . '/jwt_yii3_di_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            foreach (array_diff(scandir($this->tempDir), ['.', '..']) as $f) {
                unlink("{$this->tempDir}/{$f}");
            }
            rmdir($this->tempDir);
        }
    }

    private function di(): array
    {
        return require __DIR__ . '/../src/erik-jwt/Yii3/config/di.php';
    }

    private function params(array $jwt): array
    {
        return ['jwt' => $jwt];
    }

    private function container(array $params, array $services = []): \Psr\Container\ContainerInterface
    {
        $config = new class($params) {
            private $params;

            public function __construct(array $params)
            {
                $this->params = $params;
            }

            public function get(string $key)
            {
                return $key === 'params' ? $this->params : null;
            }
        };

        return new class($config, $services) implements \Psr\Container\ContainerInterface {
            private $config;
            private $services;

            public function __construct($config, array $services)
            {
                $this->config   = $config;
                $this->services = $services;
            }

            public function get(string $id)
            {
                if ($id === \Yiisoft\Config\Config::class) {
                    return $this->config;
                }
                if ($id === \Psr\Http\Message\ResponseFactoryInterface::class) {
                    return new \JwtTestYii3ResponseFactory();
                }
                if (array_key_exists($id, $this->services)) {
                    return $this->services[$id];
                }
                throw new \RuntimeException("Unexpected service: {$id}");
            }

            public function has(string $id): bool
            {
                return array_key_exists($id, $this->services);
            }
        };
    }

    public function testJwtClosureBuildsWorkingInstance(): void
    {
        $di = $this->di();
        $this->assertArrayHasKey(JWT::class, $di);
        $this->assertArrayHasKey(Middleware::class, $di);

        $container = $this->container($this->params([
            'secret_key' => self::SECRET,
            'storage'    => ['type' => 'file', 'path' => $this->tempDir],
        ]));
        $jwt = $di[JWT::class]($container);
        $this->assertInstanceOf(JWT::class, $jwt);

        $token = $jwt->encode(['uid' => 5]);
        $this->assertSame(5, $jwt->decode($token)['uid']);
    }

    public function testMiddlewareClosureUsesExceptFromParams(): void
    {
        $di = $this->di();
        $params = $this->params([
            'secret_key' => self::SECRET,
            'storage'    => ['type' => 'file', 'path' => $this->tempDir],
            'middleware' => ['except' => ['api/login']],
        ]);
        $jwt = $di[JWT::class]($this->container($params));
        $container = $this->container($params, [JWT::class => $jwt]);
        $middleware = $di[Middleware::class]($container);
        $this->assertInstanceOf(Middleware::class, $middleware);

        $handler = new \JwtTestPsrHandler(new \JwtTestYii3Response());
        $this->assertSame(200, $middleware->process(new \JwtTestPsrRequest('api/login'), $handler)->getStatusCode());
        $this->assertSame(401, $middleware->process(new \JwtTestPsrRequest('api/profile'), $handler)->getStatusCode());
    }

    public function testRedisStorageWithoutConnectionIdThrowsStorageError(): void
    {
        $di = $this->di();
        $container = $this->container($this->params([
            'secret_key' => self::SECRET,
            'storage'    => ['type' => 'redis'],
        ]));

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::STORAGE_ERROR);
        $di[JWT::class]($container);
    }

    public function testDatabaseStorageResolvesPdoFromContainer(): void
    {
        $di = $this->di();
        $db = new class(new \PDO('sqlite::memory:')) {
            private $pdo;

            public function __construct($pdo)
            {
                $this->pdo = $pdo;
            }

            public function getPDO()
            {
                return $this->pdo;
            }
        };
        $container = $this->container($this->params([
            'secret_key' => self::SECRET,
            'storage'    => ['type' => 'database', 'connection' => 'db', 'table_name' => 'jwt_blacklist_di'],
        ]), ['db' => $db]);

        $jwt = $di[JWT::class]($container);
        $token = $jwt->encode(['uid' => 6]);
        $this->assertSame(6, $jwt->decode($token)['uid']);
    }
}
