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

use Exception;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT as FirebaseJWT;
use Firebase\JWT\Key;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class JWT
{
    private $secretKey;
    private $verifyKey;
    private $algorithm;
    private $tokenStorage;
    private $issuer;
    private $audience;
    private $leeway;
    private $config;
    private $logger;
    private $failOpen;

    public function __construct(
        array $config,
        ?LoggerInterface $logger = null
    ) {
        $secretKey = $config['secret_key'] ?? '';
        $algorithm = $config['algorithm'] ?? 'HS256';

        // firebase/php-jwt v7 rejects keys shorter than 32 bytes. 先校验类型，
        // 否则数组/对象配置会让 strlen() 抛 TypeError，变成 500 而不是配置错误
        if (!is_string($secretKey) || strlen($secretKey) < 32) {
            throw JWTException::configError('Secret key must be at least 32 characters (256 bits)');
        }

        // 算法拼错时 firebase 会在 encode 抛 DomainException、在 decode 把合法令牌全判为无效，
        // 表现成"到处 401"，不如启动即报配置错误
        if (!is_string($algorithm) || !isset(FirebaseJWT::$supported_algs[$algorithm])) {
            throw JWTException::configError('Unsupported algorithm: ' . (is_string($algorithm) ? $algorithm : gettype($algorithm)));
        }

        // PS256 依赖 phpseclib；不在这里拦住会在首次签发/验签时才抛 DomainException
        if ($algorithm === 'PS256' && !class_exists(\phpseclib3\Crypt\RSA::class)) {
            throw JWTException::configError('PS256 requires phpseclib/phpseclib (composer require phpseclib/phpseclib)');
        }

        $this->config       = $config;
        $this->secretKey    = $secretKey;
        // firebase v7 签名要求私钥、验签要求公钥：单密钥配置下非对称算法从私钥推导公钥，
        // 若配置里直接是公钥（只验签部署）则保持原样
        $this->verifyKey    = $secretKey;
        if (
            in_array($algorithm, ['RS256', 'RS384', 'RS512', 'PS256', 'ES256', 'ES256K', 'ES384'], true)
            && function_exists('openssl_pkey_get_private')
        ) {
            $privateKey = @openssl_pkey_get_private($secretKey);
            if ($privateKey !== false) {
                $details = @openssl_pkey_get_details($privateKey);
                if (is_array($details) && isset($details['key'])) {
                    $this->verifyKey = $details['key'];
                }
            }
        }
        if ($algorithm === 'EdDSA') {
            // 64 字节 sodium 密钥对（seed + 公钥）验签时只能用后 32 字节公钥；
            // 配置直接给 32 字节公钥（只验签部署）时 edDsaPublicKey() 返回 null，保持原样
            $this->verifyKey = self::edDsaPublicKey($secretKey) ?? $secretKey;
        }
        $this->algorithm    = $algorithm;
        $this->issuer       = $config['issuer'] ?? '';
        $this->audience     = $config['audience'] ?? '';
        $this->leeway       = (int)($config['leeway'] ?? 0);
        $this->tokenStorage = $config['_token_storage'] ?? new FileTokenStorage();
        $this->logger       = $logger ?? new NullLogger();
        // 黑名单存储故障时的策略：false（默认）拒绝所有令牌，true 放行并记 error 日志
        $this->failOpen     = (bool) ($config['storage']['fail_open'] ?? false);
    }

    /**
     * 生成JWT令牌
     */
    public function encode(array $payload, int $expire = 0, array $headers = []): string
    {
        unset($headers['alg']);
        $config = $this->config;
        if ($expire === 0) {
            $expire = (isset($payload['token_type']) && $payload['token_type'] === 'refresh')
                ? ($config['refresh_expire'] ?? 7200)
                : ($config['default_expire'] ?? 3600);
        }
        $now = time();
        $defaultPayload = [
            'iss' => $this->issuer,
            'aud' => $this->audience,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $expire,
            'jti' => $this->generateJti()
        ];

        $finalPayload = array_merge($payload, $defaultPayload);

        return FirebaseJWT::encode($finalPayload, $this->secretKey, $this->algorithm, null, $headers);
    }

    /**
     * 解码并验证JWT令牌
     *
     * 默认拒绝刷新令牌：刷新令牌有效期更长，且刷新时会轮换，把它当访问令牌用
     * 等于让"登出/轮换"失效。确实需要读取刷新令牌时显式传 $allowRefresh = true。
     */
    public function decode(string $token, bool $allowRefresh = false): array
    {
        return $this->decodeWithLeeway($token, $allowRefresh);
    }

    private function decodeWithLeeway(string $token, bool $allowRefresh = false): array
    {
        try {
            // FirebaseJWT::$leeway is a global static. 只在纯计算的签名校验期间改它，
            // 黑名单查询含存储 I/O（协程可在此让出），不能把全局窗口拉长到那一步
            $previousLeeway = FirebaseJWT::$leeway;
            try {
                FirebaseJWT::$leeway = $this->leeway;
                $decoded = FirebaseJWT::decode($token, new Key($this->verifyKey, $this->algorithm));
            } finally {
                FirebaseJWT::$leeway = $previousLeeway;
            }
            $payload = (array) $decoded;
            // 无 exp 的令牌永不过期，也无法被黑名单回收；本库签发的令牌始终带 exp
            if (!isset($payload['exp'])) {
                throw JWTException::invalid('Token must contain exp');
            }
            if ($this->issuer !== '' && ($payload['iss'] ?? null) !== $this->issuer) {
                throw JWTException::invalid('Invalid issuer');
            }
            if ($this->audience !== '' && !$this->audMatches($payload['aud'] ?? null)) {
                throw JWTException::invalid('Invalid audience');
            }
            if (!$allowRefresh && ($payload['token_type'] ?? null) === 'refresh') {
                throw JWTException::invalid('Refresh token cannot be used as an access token');
            }

            if (isset($payload['jti'])) {
                // 签名合法但 jti 不是字符串（如对接其他签发方）时不能把数组传给存储层，
                // 否则 TypeError 会绕过下面的 JWTException 处理变成 500
                if (!is_string($payload['jti'])) {
                    throw JWTException::invalid('Invalid jti claim');
                }
                if ($this->isBlacklistedJti($payload['jti'])) {
                    throw JWTException::blacklisted();
                }
            }

            return $payload;
        } catch (JWTException $e) {
            $this->logger->info($e->getMessage());
            throw $e;
        } catch (ExpiredException $e) {
            $this->logger->info($e->getMessage());
            throw JWTException::expired();
        } catch (\Throwable $e) {
            // 令牌字段类型异常（如 kid 为数组）会让 firebase 抛 TypeError；
            // 这是输入问题，应返回 401 而不是 500
            $this->logger->error($e->getMessage());
            throw JWTException::invalid($e->getMessage());
        }
    }

    /**
     * 查询 jti 是否在黑名单。存储故障时按 storage.fail_open 决定放行还是抛出。
     */
    private function isBlacklistedJti(string $jti): bool
    {
        try {
            return $this->tokenStorage->isBlacklisted($jti);
        } catch (JWTException $e) {
            if ($e->getCode() !== JWTException::STORAGE_ERROR || !$this->failOpen) {
                throw $e;
            }
            $this->logger->error('Blacklist check failed, fail-open enabled: ' . $e->getMessage());
            return false;
        }
    }

    private function audMatches($payloadAud): bool
    {
        if (is_array($payloadAud)) {
            return in_array($this->audience, $payloadAud, true);
        }
        return $payloadAud === $this->audience;
    }

    /**
     * 验证令牌而不抛出异常（decode 内部已检查黑名单）
     */
    public function validate(string $token, bool $allowRefresh = false): bool
    {
        try {
            $this->decode($token, $allowRefresh);
            return true;
        } catch (Exception $e) {
            $this->logger->warning($e->getMessage());
            return false;
        }
    }

    /**
     * 刷新令牌
     *
     * $newExpire 为 0 时使用配置的 refresh_expire（默认 7200 秒），与 encode() 保持一致。
     */
    public function refresh(string $token, int $newExpire = 0): string
    {
        $payload = $this->decode($token, true);

        if (($payload['token_type'] ?? '') !== 'refresh') {
            throw JWTException::invalid('Only refresh tokens can be refreshed');
        }

        // 没有 jti / exp 的刷新令牌无法轮换、也无法回收，直接拒绝
        if (!is_string($payload['jti'] ?? null) || $payload['jti'] === '') {
            throw JWTException::invalid('Refresh token must contain jti');
        }
        if (!is_numeric($payload['exp'] ?? null)) {
            throw JWTException::invalid('Refresh token must contain exp');
        }

        $oldExp = (int) $payload['exp'];
        if ($oldExp <= time()) {
            throw JWTException::expired();
        }

        $oldJti = $payload['jti'];
        unset($payload['iat'], $payload['nbf'], $payload['exp'], $payload['jti']);
        // 先签发再领取：签发失败（如运行期算法/密钥问题）时旧刷新令牌不会被白白作废
        $newToken = $this->encode($payload, $newExpire);

        if ($this->tokenStorage instanceof AtomicTokenStorageInterface) {
            // 原子领取：并发提交同一刷新令牌时只有一个请求能赢
            if (!$this->tokenStorage->claim($oldJti, $oldExp)) {
                throw JWTException::invalid('Refresh token has already been used');
            }
        } else {
            // 自定义存储不支持原子领取，退回旧的先查后写（并发下不保证一次性）；
            // 拉黑失败仍换发新令牌会让旧刷新令牌继续可用，必须按存储故障拒绝
            if (!$this->tokenStorage->blacklist($oldJti, $oldExp)) {
                throw JWTException::storageError('Failed to revoke refresh token');
            }
        }

        return $newToken;
    }

    /**
     * 生成唯一的JWT ID
     */
    private function generateJti(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * 从 EdDSA（Ed25519）密钥对推导 base64url 公钥；不是 64 字节密钥对时返回 null。
     */
    private static function edDsaPublicKey(string $keyMaterial): ?string
    {
        $lines   = array_filter(explode("\n", $keyMaterial));
        $encoded = (string) end($lines);
        $decoded = base64_decode(strtr($encoded, '-_', '+/'));
        if ($decoded === false || strlen($decoded) !== 64) {
            return null;
        }
        // sodium 密钥对布局：seed(32) || 公钥(32)
        $publicKey = substr($decoded, 32);

        return rtrim(strtr(base64_encode($publicKey), '+/', '-_'), '=');
    }

    /**
     * 将令牌加入黑名单
     */
    public function blacklist(string $token): bool
    {
        try {
            $payload = $this->decode($token, true);
            if (!isset($payload['jti'])) {
                return false;
            }

            // 无 exp 的令牌没有可回收期限，expire_time 传 0 时各存储都按"已过期"跳过
            return $this->tokenStorage->blacklist($payload['jti'], (int) ($payload['exp'] ?? 0));
        } catch (JWTException $e) {
            // 如果是黑名单或过期异常，仍然尝试加入黑名单
            if (
                $e->getCode() === JWTException::TOKEN_BLACKLISTED ||
                $e->getCode() === JWTException::TOKEN_EXPIRED
            ) {
                try {
                    $payload = $this->getPayloadWithoutValidation($token);
                    if (isset($payload['jti']) && is_numeric($payload['exp'] ?? null)) {
                        return $this->tokenStorage->blacklist($payload['jti'], (int) $payload['exp']);
                    }
                } catch (JWTException $e) {
                    if ($e->getCode() === JWTException::STORAGE_ERROR) {
                        throw $e;
                    }
                    $this->logger->warning($e->getMessage());
                }
            }
            $this->logger->error($e->getMessage());
            return false;
        } catch (Exception $e) {
            $this->logger->error($e->getMessage());
            return false;
        }
    }

    /**
     * 检查令牌是否在黑名单中
     *
     * 只按 jti 查黑名单，不验证签名（单次存储读取）。安全关键的校验路径请先 decode()；
     * 不要用本方法单独做鉴权判断——伪造的未签名令牌同样会走到这里。
     * 存储故障遵循 storage.fail_open 策略：默认抛 STORAGE_ERROR，fail_open=true 时记日志并返回 false。
     */
    public function isBlacklisted(string $token): bool
    {
        try {
            $payload = $this->getPayloadWithoutValidation($token);
        } catch (\Throwable $e) {
            // 含 TypeError/Error：这里是未验证令牌的入口，任何输入都不能变成 500
            $this->logger->error($e->getMessage());
            return false;
        }

        if (!isset($payload['jti'])) {
            return false;
        }

        return $this->isBlacklistedJti($payload['jti']);
    }

    /**
     * 获取令牌 payload 而不验证
     */
    public function getPayloadWithoutValidation(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new JWTException('Invalid token structure');
        }

        $payload = $parts[1];
        $remainder = strlen($payload) % 4;
        if ($remainder) {
            $payload .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(str_replace(['-', '_'], ['+', '/'], $payload));
        $result = json_decode($decoded, true);
        if (!is_array($result)) {
            return [];
        }

        // 未验证令牌的 jti 不可信：伪造 {"jti":[...]} 会让 storage 的 string 参数抛 TypeError
        if (isset($result['jti']) && !is_string($result['jti'])) {
            unset($result['jti']);
        }

        return $result;
    }

    /**
     * 设置令牌存储
     */
    public function setTokenStorage(TokenStorageInterface $tokenStorage): void
    {
        $this->tokenStorage = $tokenStorage;
    }

    /**
     * 从当前请求提取 Bearer token，未携带时返回空串。
     *
     * 依次检查 $_SERVER['HTTP_AUTHORIZATION']、REDIRECT_HTTP_AUTHORIZATION
     * （Apache / nginx 重写转发后的落点）与 getallheaders()（大小写不敏感），
     * 适用于原生 PHP 与 PHP-FPM。
     */
    public static function requestToken(): string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

        if ($header === '' && function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $name => $value) {
                    if (strcasecmp((string) $name, 'Authorization') === 0) {
                        $header = (string) $value;
                        break;
                    }
                }
            }
        }

        return self::bearerToken($header);
    }

    public static function bearerToken($header): string
    {
        if (is_string($header) && strncasecmp($header, 'Bearer ', 7) === 0) {
            // 容忍 "Bearer  <token>" 这类多余空白
            return trim(substr($header, 7));
        }
        return '';
    }

    /**
     * 把密钥写入 .env，写入成功返回 true。
     *
     * 返回 false 表示 .env 不存在或不可写 —— 调用方（安装命令）必须据此提示用户，
     * 否则会出现"安装成功"但密钥并未落盘的假象。
     */
    public static function writeEnvSecret(string $envPath, string $key, string $secret): bool
    {
        if (!file_exists($envPath)) {
            return false;
        }
        $envContent = file_get_contents($envPath);
        if ($envContent === false) {
            return false;
        }

        $pattern = '/^' . preg_quote($key, '/') . '=.*$/m';
        if (preg_match($pattern, $envContent)) {
            // 反斜杠与 $ 都要转义，否则替换串里的 \1 / $1 会被 preg_replace 当反向引用吞掉
            $replacement = str_replace(['\\', '$'], ['\\\\', '\\$'], $key . '=' . $secret);
            $envContent  = preg_replace($pattern, $replacement, $envContent) ?? $envContent;
        } else {
            $envContent .= "\n{$key}={$secret}\n";
        }

        return file_put_contents($envPath, $envContent, LOCK_EX) !== false;
    }

    /**
     * 获取当前使用的算法
     */
    public function getAlgorithm(): string
    {
        return $this->algorithm;
    }

    /**
     * 清理过期的黑名单条目
     */
    public function cleanup(): bool
    {
        return $this->tokenStorage->cleanup();
    }
}
