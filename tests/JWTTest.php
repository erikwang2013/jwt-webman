<?php
declare(strict_types=1);
namespace Erikwang2013\Jwt\Tests;
use Erikwang2013\Jwt\AtomicTokenStorageInterface;
use Erikwang2013\Jwt\JWT;
use Erikwang2013\Jwt\JWTException;
use Erikwang2013\Jwt\FileTokenStorage;
use Erikwang2013\Jwt\TokenStorageInterface;
use Firebase\JWT\JWT as FirebaseJWT;
use PHPUnit\Framework\TestCase;

class JWTTest extends TestCase
{
    private $validConfig;
    private $tempDir;
    private $storage;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/jwt_test_' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0755, true);
        $this->storage = new FileTokenStorage($this->tempDir);
        $this->validConfig = [
            'secret_key'     => 'this-is-a-very-secure-secret-key-for-testing-256bits',
            'algorithm'      => 'HS256',
            'issuer'         => 'test-issuer',
            'audience'       => 'test-audience',
            'leeway'         => 0,
            'default_expire' => 3600,
            'refresh_expire' => 7200,
            '_token_storage' => $this->storage,
        ];
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tempDir)) {
            $files = array_diff(scandir($this->tempDir), ['.', '..']);
            foreach ($files as $f) { unlink("{$this->tempDir}/{$f}"); }
            rmdir($this->tempDir);
        }
    }

    /**
     * 存储全部操作都失败的替身，用于验证 fail_open 策略。
     */
    private function brokenStorage(): TokenStorageInterface
    {
        return new class implements TokenStorageInterface {
            public function blacklist(string $jti, int $expireTime): bool
            {
                throw JWTException::storageError('storage down');
            }

            public function isBlacklisted(string $jti): bool
            {
                throw JWTException::storageError('storage down');
            }

            public function cleanup(): bool
            {
                throw JWTException::storageError('storage down');
            }
        };
    }

    public function testStorageFailureIsFailClosedByDefault(): void
    {
        $config = $this->validConfig;
        $config['_token_storage'] = $this->brokenStorage();
        $jwt = new JWT($config);
        $token = $jwt->encode(['uid' => 1]);

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::STORAGE_ERROR);
        $jwt->decode($token);
    }

    public function testStorageFailureWithFailOpenStillDecodes(): void
    {
        $config = $this->validConfig;
        $config['_token_storage'] = $this->brokenStorage();
        $config['storage'] = ['fail_open' => true];
        $jwt = new JWT($config);
        $token = $jwt->encode(['uid' => 1]);

        $this->assertSame(1, $jwt->decode($token)['uid']);
    }

    public function testIsBlacklistedStorageFailureIsFailClosedByDefault(): void
    {
        $config = $this->validConfig;
        $config['_token_storage'] = $this->brokenStorage();
        $jwt = new JWT($config);
        $token = $jwt->encode(['uid' => 1]);

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::STORAGE_ERROR);
        $jwt->isBlacklisted($token);
    }

    public function testIsBlacklistedStorageFailureWithFailOpenReturnsFalse(): void
    {
        $config = $this->validConfig;
        $config['_token_storage'] = $this->brokenStorage();
        $config['storage'] = ['fail_open' => true];
        $jwt = new JWT($config);
        $token = $jwt->encode(['uid' => 1]);

        $this->assertFalse($jwt->isBlacklisted($token));
    }

    public function testRefreshDoesNotClaimTokenWhenEncodeFails(): void
    {
        $storage = new class implements TokenStorageInterface, AtomicTokenStorageInterface {
            public $claims = 0;

            public function blacklist(string $jti, int $expireTime): bool
            {
                $this->claims++;
                return true;
            }

            public function isBlacklisted(string $jti): bool
            {
                return false;
            }

            public function cleanup(): bool
            {
                return true;
            }

            public function claim(string $jti, int $expireTime): bool
            {
                $this->claims++;
                return true;
            }
        };
        $config = $this->validConfig;
        $config['_token_storage'] = $storage;
        $refresh = (new JWT($config))->encode(['uid' => 1, 'token_type' => 'refresh']);

        $failing = new class($config) extends JWT {
            public function encode(array $payload, int $expire = 0, array $headers = []): string
            {
                throw new \RuntimeException('encode failed');
            }
        };

        try {
            $failing->refresh($refresh);
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame('encode failed', $e->getMessage());
        }
        // 签发失败时旧刷新令牌不应被领取/拉黑
        $this->assertSame(0, $storage->claims);
    }

    public function testRefreshUsesConfiguredRefreshExpire(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1, 'token_type' => 'refresh']);
        $payload = $jwt->getPayloadWithoutValidation($jwt->refresh($token));

        // refresh() 不传过期时间时使用配置的 refresh_expire（7200），而不是硬编码值
        $this->assertEqualsWithDelta(time() + 7200, $payload['exp'], 5);
    }

    public function testRequestTokenReadsServerAndRedirectHeaders(): void
    {
        $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer redirected-token';
        $this->assertSame('redirected-token', JWT::requestToken());
        unset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer direct-token';
        $this->assertSame('direct-token', JWT::requestToken());
        unset($_SERVER['HTTP_AUTHORIZATION']);

        $this->assertSame('', JWT::requestToken());
    }

    public function testEncodeDecode(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 123, 'role' => 'admin']);
        $this->assertIsString($token);
        $parts = explode('.', $token);
        $this->assertCount(3, $parts);

        $payload = $jwt->decode($token);
        $this->assertSame(123, $payload['uid']);
        $this->assertSame('admin', $payload['role']);
    }

    public function testEncodeWithCustomExpire(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1], 1800);
        $payload = $jwt->decode($token);
        $this->assertSame(1, $payload['uid']);
    }

    public function testPayloadContainsStandardClaims(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1]);
        $payload = $jwt->decode($token);
        $this->assertArrayHasKey('iss', $payload);
        $this->assertArrayHasKey('aud', $payload);
        $this->assertArrayHasKey('iat', $payload);
        $this->assertArrayHasKey('nbf', $payload);
        $this->assertArrayHasKey('exp', $payload);
        $this->assertArrayHasKey('jti', $payload);
        $this->assertSame('test-issuer', $payload['iss']);
        $this->assertSame('test-audience', $payload['aud']);
    }

    public function testEncodeWithHeaders(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1], 3600, ['kid' => 'key-1']);
        $payload = $jwt->decode($token);
        $this->assertSame(1, $payload['uid']);
    }

    public function testEncodeRefreshToken(): void
    {
        $config = $this->validConfig;
        $config['refresh_expire'] = 14400;
        $jwt = new JWT($config);
        $token = $jwt->encode(['uid' => 1, 'token_type' => 'refresh']);
        $payload = $jwt->decode($token, true);
        $this->assertSame(1, $payload['uid']);
        $this->assertSame('refresh', $payload['token_type']);
    }

    public function testRefreshTokenIsRejectedByDefault(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1, 'token_type' => 'refresh']);

        // 刷新令牌有效期更长，不能当访问令牌使用
        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->decode($token);
    }

    public function testUnsupportedAlgorithmFailsFastAtConstruction(): void
    {
        $config = $this->validConfig;
        $config['algorithm'] = 'hs256'; // 大小写拼错

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::CONFIG_ERROR);
        new JWT($config);
    }

    public function testNonStringSecretKeyFailsAsConfigError(): void
    {
        $config = $this->validConfig;
        $config['secret_key'] = ['not-a-string'];

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::CONFIG_ERROR);
        new JWT($config);
    }

    public function testNonStringAlgorithmFailsAsConfigError(): void
    {
        $config = $this->validConfig;
        $config['algorithm'] = ['HS256'];

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::CONFIG_ERROR);
        new JWT($config);
    }

    public function testForgedNonStringJtiDoesNotCauseFatalError(): void
    {
        $jwt = new JWT($this->validConfig);

        // 未验证令牌的 payload 完全可控；jti 是数组时不能让它变成 TypeError/500
        $b64 = fn ($data) => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
        $forged = $b64(['alg' => 'HS256']) . '.' . $b64(['jti' => ['a'], 'exp' => time() + 60]) . '.sig';

        $this->assertFalse($jwt->isBlacklisted($forged));
        $this->assertSame([], array_intersect_key($jwt->getPayloadWithoutValidation($forged), ['jti' => null]));
    }

    public function testSignedNonStringJtiIsRejectedAsInvalid(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = FirebaseJWT::encode([
            'uid' => 1,
            'iss' => 'test-issuer',
            'aud' => 'test-audience',
            'exp' => time() + 60,
            'jti' => ['a'],
        ], $this->validConfig['secret_key'], 'HS256');

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->decode($token);
    }

    public function testSignedNonStringKidIsRejectedAsInvalid(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = FirebaseJWT::encode([
            'uid' => 1,
            'iss' => 'test-issuer',
            'aud' => 'test-audience',
            'exp' => time() + 60,
        ], $this->validConfig['secret_key'], 'HS256', null, ['kid' => ['a']]);

        // firebase 把数组 kid 传给 string 参数会抛 TypeError；应转成 401 而不是 500
        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->decode($token);
    }

    public function testBearerTokenTrimsExtraWhitespace(): void
    {
        $this->assertSame('abc.def.ghi', JWT::bearerToken('Bearer  abc.def.ghi '));
        $this->assertSame('', JWT::bearerToken('Basic xyz'));
    }

    public function testValidateValidToken(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1]);
        $this->assertTrue($jwt->validate($token));
    }

    public function testValidateInvalidToken(): void
    {
        $jwt = new JWT($this->validConfig);
        $this->assertFalse($jwt->validate('invalid.token.string'));
    }

    public function testDecodeExpiredTokenThrows(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1], -7200);

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_EXPIRED);
        $jwt->decode($token);
    }

    public function testDecodeInvalidTokenThrows(): void
    {
        $jwt = new JWT($this->validConfig);
        $this->expectException(JWTException::class);
        $jwt->decode('invalid.token.here');
    }

    public function testTokenWithoutExpIsRejected(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = FirebaseJWT::encode([
            'uid' => 1,
            'iss' => 'test-issuer',
            'aud' => 'test-audience',
        ], $this->validConfig['secret_key'], 'HS256');

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->decode($token);
    }

    public function testBlacklistAndCheck(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1]);
        $this->assertTrue($jwt->blacklist($token));
        $this->assertTrue($jwt->isBlacklisted($token));
    }

    public function testDecodeBlacklistedTokenThrows(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1]);
        $jwt->blacklist($token);

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_BLACKLISTED);
        $jwt->decode($token);
    }

    public function testRefresh(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1, 'token_type' => 'refresh']);
        $newToken = $jwt->refresh($token, 3600);

        $this->assertNotSame($token, $newToken);
        $payload = $jwt->decode($newToken, true);
        $this->assertSame(1, $payload['uid']);
    }

    public function testRefreshBlacklistsOldToken(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1, 'token_type' => 'refresh']);
        $jwt->refresh($token);

        $this->assertTrue($jwt->isBlacklisted($token));
    }

    public function testRefreshTokenCannotBeUsedTwice(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1, 'token_type' => 'refresh']);
        $jwt->refresh($token);

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_BLACKLISTED);
        $jwt->refresh($token);
    }

    public function testRefreshRequiresJti(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = FirebaseJWT::encode([
            'uid' => 1,
            'token_type' => 'refresh',
            'iss' => 'test-issuer',
            'aud' => 'test-audience',
            'exp' => time() + 3600,
        ], $this->validConfig['secret_key'], 'HS256');

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->refresh($token);
    }

    public function testRefreshRequiresExp(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = FirebaseJWT::encode([
            'uid' => 1,
            'token_type' => 'refresh',
            'iss' => 'test-issuer',
            'aud' => 'test-audience',
            'jti' => bin2hex(random_bytes(16)),
        ], $this->validConfig['secret_key'], 'HS256');

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->refresh($token);
    }

    public function testRefreshRejectsLostClaim(): void
    {
        // 模拟两个并发刷新都通过了 decode 的黑名单检查，但本请求在原子领取时落败
        $storage = new class implements TokenStorageInterface, AtomicTokenStorageInterface {
            public function blacklist(string $jti, int $expireTime): bool { return true; }
            public function isBlacklisted(string $jti): bool { return false; }
            public function cleanup(): bool { return true; }
            public function claim(string $jti, int $expireTime): bool { return false; }
        };
        $config = $this->validConfig;
        $config['_token_storage'] = $storage;

        $jwt = new JWT($config);
        $token = $jwt->encode(['uid' => 1, 'token_type' => 'refresh']);

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->refresh($token);
    }

    public function testRefreshRejectsNonAtomicStorageThatFailsToBlacklist(): void
    {
        // 非原子存储的 blacklist() 返回 false 表示旧刷新令牌没能撤销，
        // 此时不能继续换发新令牌，否则同一令牌可被反复使用
        $storage = new class implements TokenStorageInterface {
            public function blacklist(string $jti, int $expireTime): bool { return false; }
            public function isBlacklisted(string $jti): bool { return false; }
            public function cleanup(): bool { return true; }
        };
        $config = $this->validConfig;
        $config['_token_storage'] = $storage;

        $jwt = new JWT($config);
        $token = $jwt->encode(['uid' => 1, 'token_type' => 'refresh']);

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::STORAGE_ERROR);
        $this->expectExceptionMessage('Failed to revoke refresh token');
        $jwt->refresh($token);
    }

    public function testGetPayloadWithoutValidation(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 42, 'name' => 'test']);
        $payload = $jwt->getPayloadWithoutValidation($token);
        $this->assertSame(42, $payload['uid']);
        $this->assertSame('test', $payload['name']);
    }

    public function testGetPayloadInvalidStructure(): void
    {
        $jwt = new JWT($this->validConfig);
        $this->expectException(JWTException::class);
        $jwt->getPayloadWithoutValidation('not-a-jwt');
    }

    public function testGetAlgorithm(): void
    {
        $jwt = new JWT($this->validConfig);
        $this->assertSame('HS256', $jwt->getAlgorithm());
    }

    public function testCleanup(): void
    {
        $jwt = new JWT($this->validConfig);
        $this->assertTrue($jwt->cleanup());
    }

    public function testSetTokenStorage(): void
    {
        $jwt = new JWT($this->validConfig);
        $newStorage = new FileTokenStorage($this->tempDir . '_alt');
        @mkdir($this->tempDir . '_alt', 0755, true);
        $jwt->setTokenStorage($newStorage);
        $this->assertTrue(true);
        @rmdir($this->tempDir . '_alt');
    }

    public function testBlacklistAlreadyBlacklistedToken(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1]);
        $jwt->blacklist($token);
        // Try to blacklist again - should not throw
        $result = $jwt->blacklist($token);
        $this->assertIsBool($result);
    }

    public function testIsBlacklistedInvalidToken(): void
    {
        $jwt = new JWT($this->validConfig);
        $this->assertFalse($jwt->isBlacklisted('invalid.token.here'));
    }

    public function testDecodeRejectsWrongIssuer(): void
    {
        $config = $this->validConfig;
        $config['issuer'] = 'issuer-a';
        $jwt = new JWT($config);
        $token = FirebaseJWT::encode(
            ['uid' => 1, 'exp' => time() + 3600, 'iss' => 'issuer-b'],
            $config['secret_key'],
            'HS256'
        );

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->decode($token);
    }

    public function testDecodeAcceptsMatchingIssuer(): void
    {
        $config = $this->validConfig;
        $config['issuer'] = 'issuer-a';
        $jwt = new JWT($config);
        $token = $jwt->encode(['uid' => 1]);
        $payload = $jwt->decode($token);
        $this->assertSame('issuer-a', $payload['iss']);
    }

    public function testDecodeRejectsWrongAudience(): void
    {
        $config = $this->validConfig;
        $config['audience'] = 'audience-a';
        $jwt = new JWT($config);
        $token = FirebaseJWT::encode(
            ['uid' => 1, 'exp' => time() + 3600, 'aud' => 'audience-b'],
            $config['secret_key'],
            'HS256'
        );

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->decode($token);
    }

    public function testDecodeAcceptsMatchingAudience(): void
    {
        $config = $this->validConfig;
        $config['audience'] = 'audience-a';
        $jwt = new JWT($config);
        $token = $jwt->encode(['uid' => 1]);
        $payload = $jwt->decode($token);
        $this->assertSame('audience-a', $payload['aud']);
    }

    public function testEmptyIssuerConfigAllowsMissingIss(): void
    {
        $config = $this->validConfig;
        $config['issuer'] = '';
        $config['audience'] = '';
        $jwt = new JWT($config);
        $token = FirebaseJWT::encode(
            ['uid' => 1, 'exp' => time() + 3600],
            $config['secret_key'],
            'HS256'
        );
        $payload = $jwt->decode($token);
        $this->assertSame(1, $payload['uid']);
    }

    public function testEncodeIgnoresProtectedClaims(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1, 'exp' => time() + 999999, 'jti' => 'aaaa']);
        $payload = $jwt->decode($token);

        $expected = time() + $this->validConfig['default_expire'];
        $this->assertGreaterThanOrEqual($expected - 5, $payload['exp']);
        $this->assertLessThanOrEqual($expected + 5, $payload['exp']);
        $this->assertNotSame('aaaa', $payload['jti']);
        $this->assertSame(32, strlen($payload['jti']));
        $this->assertTrue(ctype_xdigit($payload['jti']));
    }

    public function testRefreshRejectsAccessToken(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1]);

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $this->expectExceptionMessage('Only refresh tokens can be refreshed');
        $jwt->refresh($token);
    }

    public function testDecodeWithLeewayAcceptsRecentlyExpiredToken(): void
    {
        $config = $this->validConfig;
        $config['leeway'] = 60;
        $jwt = new JWT($config);
        $token = $jwt->encode(['uid' => 1], -30);
        $payload = $jwt->decode($token);
        $this->assertSame(1, $payload['uid']);
    }

    public function testBlacklistTokenWithoutJtiReturnsFalse(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = FirebaseJWT::encode(
            ['uid' => 1, 'exp' => time() + 3600, 'iss' => 'test-issuer', 'aud' => 'test-audience'],
            $this->validConfig['secret_key'],
            'HS256'
        );
        $this->assertFalse($jwt->blacklist($token));
    }

    public function testBlacklistExpiredTokenReturnsTrue(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1], -7200);
        $this->assertTrue($jwt->blacklist($token));
    }

    public function testIsBlacklistedExpiredBlacklistedTokenReturnsFalse(): void
    {
        // An expired token is reported as expired, not as blacklisted
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 1], -7200);
        $this->assertTrue($jwt->blacklist($token));
        $this->assertFalse($jwt->isBlacklisted($token));
    }
}
