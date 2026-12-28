<?php
declare(strict_types=1);
namespace Erikwang2013\Jwt\Tests;
use Erikwang2013\Jwt\FileTokenStorage;
use Erikwang2013\Jwt\JWT;
use Erikwang2013\Jwt\JWTException;
use Firebase\JWT\JWT as FirebaseJWT;
use PHPUnit\Framework\TestCase;

class SignatureSecurityTest extends TestCase
{
    private $validConfig;
    private $tempDir;
    private $storage;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/jwt_sig_test_' . bin2hex(random_bytes(8));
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

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        $pad = strlen($data) % 4;
        if ($pad) {
            $data .= str_repeat('=', 4 - $pad);
        }
        return base64_decode(strtr($data, '-_', '+/'));
    }

    public function testTamperedPayloadRejected(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = $jwt->encode(['uid' => 123]);
        $parts = explode('.', $token);
        $payload = json_decode($this->base64UrlDecode($parts[1]), true);
        $payload['uid'] = 999;
        $tampered = $parts[0] . '.' . $this->base64UrlEncode(json_encode($payload)) . '.' . $parts[2];

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->decode($tampered);
    }

    public function testWrongKeyRejected(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = FirebaseJWT::encode(
            ['uid' => 1, 'exp' => time() + 3600],
            'a-completely-different-secret-key-32-chars-long',
            'HS256'
        );

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->decode($token);
    }

    public function testAlgNoneRejected(): void
    {
        $jwt = new JWT($this->validConfig);
        $header = $this->base64UrlEncode(json_encode(['alg' => 'none', 'typ' => 'JWT']));
        $payload = $this->base64UrlEncode(json_encode(['uid' => 1, 'exp' => time() + 3600]));
        $token = "{$header}.{$payload}.";

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->decode($token);
    }

    public function testAlgorithmConfusionRejected(): void
    {
        $jwt = new JWT($this->validConfig);
        $token = FirebaseJWT::encode(
            ['uid' => 1, 'exp' => time() + 3600],
            $this->validConfig['secret_key'],
            'HS384'
        );

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->decode($token);
    }

    private function rsaPrivateKeyPem(): string
    {
        if (!function_exists('openssl_pkey_new')) {
            $this->markTestSkipped('OpenSSL extension not available');
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key, 'Failed to generate RSA key');
        $this->assertTrue(openssl_pkey_export($key, $pem));
        return $pem;
    }

    public function testRs256RoundTripWithPrivateKeyPem(): void
    {
        $config = $this->validConfig;
        $config['secret_key'] = $this->rsaPrivateKeyPem();
        $config['algorithm'] = 'RS256';
        $jwt = new JWT($config);

        $token = $jwt->encode(['uid' => 321]);
        $this->assertSame(321, $jwt->decode($token)['uid']);
    }

    public function testRs256RejectsTokenSignedWithDifferentKey(): void
    {
        $config = $this->validConfig;
        $config['secret_key'] = $this->rsaPrivateKeyPem();
        $config['algorithm'] = 'RS256';
        $jwt = new JWT($config);

        $otherConfig = $config;
        $otherConfig['secret_key'] = $this->rsaPrivateKeyPem();
        $token = (new JWT($otherConfig))->encode(['uid' => 1]);

        $this->expectException(JWTException::class);
        $this->expectExceptionCode(JWTException::TOKEN_INVALID);
        $jwt->decode($token);
    }

    public function testRs256DecodeWorksWithPublicKeyOnlyConfig(): void
    {
        $config = $this->validConfig;
        $config['secret_key'] = $this->rsaPrivateKeyPem();
        $config['algorithm'] = 'RS256';
        $token = (new JWT($config))->encode(['uid' => 5]);

        $details = openssl_pkey_get_details(openssl_pkey_get_private($config['secret_key']));
        $config['secret_key'] = $details['key'];
        $jwt = new JWT($config);

        $this->assertSame(5, $jwt->decode($token)['uid']);
    }
}
