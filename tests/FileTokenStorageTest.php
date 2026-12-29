<?php
declare(strict_types=1);
namespace Erikwang2013\Jwt\Tests;
use Erikwang2013\Jwt\FileTokenStorage;
use Erikwang2013\Jwt\JWTException;
use PHPUnit\Framework\TestCase;

class FileTokenStorageTest extends TestCase
{
    private $tempDir;
    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/jwt_test_' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0755, true);
    }
    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) return;
        $files = array_diff(scandir($this->tempDir), ['.', '..']);
        foreach ($files as $file) {
            $path = "{$this->tempDir}/{$file}";
            is_dir($path) ? $this->rmdirRec($path) : unlink($path);
        }
        rmdir($this->tempDir);
    }
    private function rmdirRec(string $dir): void
    {
        foreach (array_diff(scandir($dir), ['.', '..']) as $f) {
            $p = "$dir/$f";
            is_dir($p) ? $this->rmdirRec($p) : unlink($p);
        }
        rmdir($dir);
    }
    public function testBlacklistAndCheck(): void
    {
        $s = new FileTokenStorage($this->tempDir);
        $jti = bin2hex(random_bytes(16));
        $this->assertTrue($s->blacklist($jti, time() + 3600));
        $this->assertTrue($s->isBlacklisted($jti));
    }
    public function testBlacklistFileIsOwnerOnly(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('POSIX file permissions are not available on Windows');
        }
        $s = new FileTokenStorage($this->tempDir);
        $jti = bin2hex(random_bytes(16));
        $s->blacklist($jti, time() + 3600);

        $this->assertSame(0600, fileperms("{$this->tempDir}/{$jti}.json") & 0777);
    }
    public function testNotBlacklisted(): void
    {
        $s = new FileTokenStorage($this->tempDir);
        $this->assertFalse($s->isBlacklisted('abcdef0123456789abcdef0123456789'));
    }
    public function testCorruptRecordFailsClosed(): void
    {
        $s = new FileTokenStorage($this->tempDir);
        $jti = bin2hex(random_bytes(16));
        file_put_contents("{$this->tempDir}/{$jti}.json", '{not-json');

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::STORAGE_ERROR);
        $s->isBlacklisted($jti);
    }
    public function testClaimIsAtomic(): void
    {
        $s = new FileTokenStorage($this->tempDir);
        $jti = bin2hex(random_bytes(16));

        $this->assertTrue($s->claim($jti, time() + 3600));
        $this->assertFalse($s->claim($jti, time() + 3600));
        $this->assertTrue($s->isBlacklisted($jti));
    }
    public function testClaimRejectsExpiredEntry(): void
    {
        $s = new FileTokenStorage($this->tempDir);
        $this->assertFalse($s->claim(bin2hex(random_bytes(16)), time() - 1));
    }
    public function testSymlinkStoragePathIsRejected(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || !function_exists('symlink')) {
            $this->markTestSkipped('symlink is not available');
        }
        $target = $this->tempDir . '_target';
        $link   = $this->tempDir . '_link';
        mkdir($target, 0700, true);
        symlink($target, $link);

        try {
            $this->expectException(JWTException::class);
            $this->expectExceptionCode(JWTException::STORAGE_ERROR);
            new FileTokenStorage($link);
        } finally {
            @unlink($link);
            @rmdir($target);
        }
    }
    public function testWorldWritableStoragePathIsRejected(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('POSIX file permissions are not available on Windows');
        }
        $dir = $this->tempDir . '_ww';
        mkdir($dir, 0777, true);
        chmod($dir, 0777);

        try {
            $this->expectException(JWTException::class);
            $this->expectExceptionCode(JWTException::STORAGE_ERROR);
            new FileTokenStorage($dir);
        } finally {
            @rmdir($dir);
        }
    }
    public function testExpiredTokenNotBlacklisted(): void
    {
        $s = new FileTokenStorage($this->tempDir);
        $jti = bin2hex(random_bytes(16));
        $s->blacklist($jti, time() - 3600);
        $this->assertFalse($s->isBlacklisted($jti));
    }
    public function testAlreadyExpiredTokenReturnsTrue(): void
    {
        $s = new FileTokenStorage($this->tempDir);
        $this->assertTrue($s->blacklist(bin2hex(random_bytes(16)), time() - 100));
    }
    public function testCleanup(): void
    {
        $s = new FileTokenStorage($this->tempDir);
        $jti = bin2hex(random_bytes(16));
        $s->blacklist($jti, time() - 3600);
        $this->assertTrue($s->cleanup());
        $this->assertFalse($s->isBlacklisted($jti));
    }
    public function testNonHexJtiIsStoredWithoutEscapingStorageDir(): void
    {
        $s = new FileTokenStorage($this->tempDir);

        // 非十六进制 jti（如迁移过来的 UUID）不再抛异常，而是转成十六进制文件名
        $this->assertTrue($s->blacklist('550e8400-e29b-41d4-a716-446655440000', time() + 3600));
        $this->assertTrue($s->isBlacklisted('550e8400-e29b-41d4-a716-446655440000'));

        // 路径穿越同样被转义，文件不会落到目录外
        $s->blacklist('../../etc/passwd', time() + 3600);
        $files = glob($this->tempDir . '/*.json') ?: [];
        $this->assertCount(2, $files);
        foreach ($files as $file) {
            $this->assertSame($this->tempDir, dirname($file));
        }
    }
    public function testGetStats(): void
    {
        $s = new FileTokenStorage($this->tempDir);
        $stats = $s->getStats();
        $this->assertArrayHasKey('total_files', $stats);
        $this->assertArrayHasKey('valid_tokens', $stats);
        $this->assertArrayHasKey('expired_tokens', $stats);
        $this->assertSame($this->tempDir, $stats['storage_path']);
    }
    public function testSetGcProbability(): void
    {
        $s = new FileTokenStorage($this->tempDir);
        $s->setGcProbability(0.5);
        $s->setGcProbability(-1.0);
        $s->setGcProbability(2.0);
        $this->assertTrue(true);
    }
    public function testGarbageCollectionIsThrottled(): void
    {
        $s = new FileTokenStorage($this->tempDir);
        $s->setGcProbability(1.0);

        // 第一次写入触发清理并写下节流标记
        $s->blacklist(bin2hex(random_bytes(16)), time() + 3600);
        $this->assertFileExists($this->tempDir . '/.gc.ts');

        // 60 秒内再次写入不再全目录清理：手工放入的过期文件仍在
        $expired = bin2hex(random_bytes(16));
        file_put_contents(
            $this->tempDir . "/{$expired}.json",
            json_encode(['jti' => $expired, 'expire_time' => time() - 100, 'created_at' => time() - 200])
        );
        $s->blacklist(bin2hex(random_bytes(16)), time() + 3600);
        $this->assertFileExists($this->tempDir . "/{$expired}.json");

        // 显式 cleanup() 不受节流影响
        $this->assertTrue($s->cleanup());
        $this->assertFileDoesNotExist($this->tempDir . "/{$expired}.json");
    }
}
