<?php
declare(strict_types=1);
namespace Erikwang2013\Jwt\Tests;
require_once __DIR__ . '/FrameworkStubs.php';
use PHPUnit\Framework\TestCase;

/**
 * 随包分发的配置模板必须能被真实加载，且环境变量 "0" 不能被 ?: 当成未设置。
 */
class ConfigTemplatesTest extends TestCase
{
    private const ENV_KEYS = [
        'JWT_SECRET_KEY', 'JWT_ALGORITHM', 'JWT_LEEWAY', 'JWT_STORAGE_TYPE',
        'JWT_STORAGE_PATH', 'JWT_STORAGE_AUTO_CREATE_TABLE', 'JWT_STORAGE_GC_PROBABILITY',
        'JWT_STORAGE_FAIL_OPEN', 'JWT_AUTO_CLEANUP',
        'JWT.SECRET_KEY', 'JWT.ALGORITHM', 'JWT.LEEWAY', 'JWT.STORAGE_TYPE',
        'JWT.STORAGE_PATH', 'JWT.STORAGE_AUTO_CREATE_TABLE', 'JWT.STORAGE_GC_PROBABILITY',
        'JWT.STORAGE_FAIL_OPEN', 'JWT.AUTO_CLEANUP',
    ];

    protected function setUp(): void
    {
        $this->clearEnv();
    }

    protected function tearDown(): void
    {
        $this->clearEnv();
    }

    private function clearEnv(): void
    {
        foreach (self::ENV_KEYS as $key) {
            putenv($key);
        }
    }

    private function setBoth(string $suffix, string $value): void
    {
        putenv('JWT_' . $suffix . '=' . $value);
        putenv('JWT.' . $suffix . '=' . $value);
    }

    /**
     * @return array<string, array{0: string, 1: ?string}>
     */
    private function templates(): array
    {
        $base = __DIR__ . '/../src/erik-jwt';

        return [
            'webman'   => [$base . '/config/plugin/erikwang2013/jwt/jwt.php', null],
            'native'   => [$base . '/Native/config/jwt.php', null],
            'laravel'  => [$base . '/Laravel/config/jwt.php', null],
            'thinkphp' => [$base . '/ThinkPHP/config/jwt.php', null],
            'hyperf'   => [$base . '/Hyperf/config/jwt.php', null],
            'yii2'     => [$base . '/Yii2/config/jwt.php', null],
            'yii3'     => [$base . '/Yii3/config/params.php', 'jwt'],
        ];
    }

    private function load(string $file, ?string $key): array
    {
        $data = require $file;
        $this->assertIsArray($data, $file);
        if ($key !== null) {
            $this->assertArrayHasKey($key, $data, $file);
            $data = $data[$key];
        }

        return $data;
    }

    public function testTemplatesLoadWithDefaults(): void
    {
        foreach ($this->templates() as $name => [$file, $key]) {
            $config = $this->load($file, $key);
            $this->assertArrayHasKey('secret_key', $config, $name);
            $this->assertSame('file', $config['storage']['type'], $name);
            $this->assertTrue($config['storage']['auto_create_table'], $name);
            $this->assertSame(0.1, $config['storage']['gc_probability'], $name);
            $this->assertFalse($config['storage']['fail_open'], $name);
            $this->assertSame(3600, $config['default_expire'], $name);
            $this->assertFalse($config['advanced']['auto_cleanup'], $name);
        }
    }

    public function testZeroEnvValuesAreNotTreatedAsUnset(): void
    {
        $this->setBoth('STORAGE_AUTO_CREATE_TABLE', '0');
        $this->setBoth('STORAGE_GC_PROBABILITY', '0');

        foreach ($this->templates() as $name => [$file, $key]) {
            $config = $this->load($file, $key);
            $this->assertFalse($config['storage']['auto_create_table'], $name);
            $this->assertSame(0.0, $config['storage']['gc_probability'], $name);
        }
    }

    public function testEnvOverridesAreParsed(): void
    {
        $this->setBoth('STORAGE_AUTO_CREATE_TABLE', '1');
        $this->setBoth('STORAGE_GC_PROBABILITY', '0.5');
        $this->setBoth('STORAGE_FAIL_OPEN', '1');
        $this->setBoth('AUTO_CLEANUP', '1');
        $this->setBoth('STORAGE_PATH', '/var/jwt');
        $this->setBoth('STORAGE_TYPE', 'redis');

        foreach ($this->templates() as $name => [$file, $key]) {
            $config = $this->load($file, $key);
            $this->assertTrue($config['storage']['auto_create_table'], $name);
            $this->assertSame(0.5, $config['storage']['gc_probability'], $name);
            $this->assertTrue($config['storage']['fail_open'], $name);
            $this->assertTrue($config['advanced']['auto_cleanup'], $name);
            $this->assertSame('/var/jwt', $config['storage']['path'], $name);
            $this->assertSame('redis', $config['storage']['type'], $name);
        }
    }
}
