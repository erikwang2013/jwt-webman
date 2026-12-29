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

class FileTokenStorage implements TokenStorageInterface, AtomicTokenStorageInterface
{
    private $storagePath;
    private $gcProbability = 0.1;

    public function __construct(?string $storagePath = null)
    {
        $this->storagePath = $storagePath ?? sys_get_temp_dir() . '/jwt_blacklist';

        // 共享临时目录可能被同机用户预先占位；不跟随符号链接，并拒绝全局可写目录
        if (is_link($this->storagePath)) {
            throw JWTException::storageError("Storage directory must not be a symlink: {$this->storagePath}");
        }

        if (!is_dir($this->storagePath)) {
            // mkdir 可能因并发创建失败，失败后复查一次
            if (!@mkdir($this->storagePath, 0700, true) && !is_dir($this->storagePath)) {
                throw JWTException::storageError("Cannot create storage directory: {$this->storagePath}");
            }
        }

        // 目录在校验后被并发替换成符号链接时，上面的 mkdir 复查会跟随链接
        if (is_link($this->storagePath)) {
            throw JWTException::storageError("Storage directory must not be a symlink: {$this->storagePath}");
        }

        $perms = @fileperms($this->storagePath);
        if ($perms !== false && ($perms & 0002)) {
            throw JWTException::storageError("Storage directory must not be world-writable: {$this->storagePath}");
        }

        // 检查目录是否可写
        if (!is_writable($this->storagePath)) {
            throw JWTException::storageError("Storage directory is not writable: {$this->storagePath}");
        }
    }

    public function blacklist(string $jti, int $expireTime): bool
    {
        $now = time();
        $ttl = $expireTime - $now;

        if ($ttl <= 0) {
            return true;
        }

        $filePath = $this->getFilePath($jti);
        $data = [
            'jti' => $jti,
            'expire_time' => $expireTime,
            'created_at' => $now
        ];

        // Atomic write: temp file + rename so concurrent reads never see a truncated JSON
        $tmpFile = $filePath . '.tmp.' . bin2hex(random_bytes(4));
        $result  = file_put_contents($tmpFile, json_encode($data), LOCK_EX);

        // 目录是 0700，但文件默认跟随 umask（常见 0644）；显式收紧，避免同主机其他用户读到 jti
        if ($result !== false) {
            @chmod($tmpFile, 0600);
        }

        if ($result === false || !rename($tmpFile, $filePath)) {
            @unlink($tmpFile);
            throw JWTException::storageError("Failed to write blacklist file: {$filePath}");
        }

        $this->garbageCollection();

        return true;
    }

    /**
     * 原子领取：fopen('x') 以 O_EXCL 创建，已存在说明令牌已被使用/拉黑。
     */
    public function claim(string $jti, int $expireTime): bool
    {
        $now = time();
        if ($expireTime <= $now) {
            return false;
        }

        $filePath = $this->getFilePath($jti);
        $data = json_encode([
            'jti' => $jti,
            'expire_time' => $expireTime,
            'created_at' => $now,
        ]);
        if ($data === false) {
            throw JWTException::storageError('Failed to encode blacklist entry');
        }

        $handle = @fopen($filePath, 'x');
        if ($handle === false) {
            // 已存在说明令牌已被使用/拉黑；其他失败（权限、磁盘）按存储故障处理
            if (file_exists($filePath)) {
                return false;
            }
            throw JWTException::storageError("Failed to create blacklist file: {$filePath}");
        }

        $written = fwrite($handle, $data);
        fclose($handle);

        if ($written !== strlen($data)) {
            @unlink($filePath);
            throw JWTException::storageError("Failed to write blacklist file: {$filePath}");
        }

        @chmod($filePath, 0600);
        $this->garbageCollection();

        return true;
    }

    public function isBlacklisted(string $jti): bool
    {
        $filePath = $this->getFilePath($jti);
        $content  = @file_get_contents($filePath);
        if ($content === false) {
            // 不存在 = 未拉黑；存在但读不了 = 存储故障，交给 fail_open 策略处理
            if (file_exists($filePath)) {
                throw JWTException::storageError("Failed to read blacklist file: {$filePath}");
            }
            return false;
        }

        $data = json_decode($content, true);
        // 写入是原子 rename，读到损坏记录说明文件被篡改或磁盘异常；
        // 静默当作"未拉黑"会绕过 fail-closed 策略
        if (!is_array($data) || !is_numeric($data['expire_time'] ?? null)) {
            throw JWTException::storageError("Corrupted blacklist file: {$filePath}");
        }

        if (time() > (int) $data['expire_time']) {
            $this->deleteExpiredFile($filePath);
            return false;
        }

        return true;
    }

    public function cleanup(): bool
    {
        $files = glob($this->storagePath . '/*.json') ?: [];
        $now = time();

        foreach ($files as $file) {
            if (!is_readable($file)) {
                continue;
            }

            $content = file_get_contents($file);
            if ($content === false) {
                continue;
            }

            $data = json_decode($content, true);
            if ($data && $now > ($data['expire_time'] ?? 0)) {
                @unlink($file);
            }
        }

        // 写入过程中崩溃会留下 *.json.tmp.*，不在上面的 glob 里，单独回收
        foreach (glob($this->storagePath . '/*.json.tmp.*') ?: [] as $tmp) {
            if (@filemtime($tmp) < $now - 3600) {
                @unlink($tmp);
            }
        }

        return true;
    }


    private function getFilePath(string $jti): string
    {
        // 非十六进制 jti（如从其他系统迁移过来的 UUID）转为十六进制文件名：
        // 既杜绝路径穿越，也不改变本库签发的十六进制 jti 的文件名
        return $this->storagePath . '/' . (ctype_xdigit($jti) ? $jti : bin2hex($jti)) . '.json';
    }

    private function garbageCollection(): void
    {
        // 先按写入概率抽样，再用时间戳文件跨进程节流：避免黑名单条目多时
        // 10% 的写入都要全目录读取/解析（每次清理至少间隔 60 秒）
        if ($this->gcProbability <= 0 || (mt_rand() / mt_getrandmax()) >= $this->gcProbability) {
            return;
        }
        $marker = $this->storagePath . '/.gc.ts';
        $now    = time();
        $last   = @file_get_contents($marker);
        if ($last !== false && $now - (int) $last < 60) {
            return;
        }
        @file_put_contents($marker, (string) $now, LOCK_EX);
        $this->cleanup();
    }

    private function deleteExpiredFile(string $filePath): void
    {
        // 并发请求可能已先删掉同一过期文件，删除失败且文件确实还在才记日志
        if (!@unlink($filePath) && file_exists($filePath)) {
            error_log("JWT: Failed to remove expired blacklist file: {$filePath}");
        }
    }

     /**
     * 设置垃圾回收概率
     */
    public function setGcProbability(float $probability): void
    {
        $this->gcProbability = max(0, min(1, $probability));
    }

    /**
     * 获取存储统计信息
     */
    public function getStats(): array
    {
        $files = glob($this->storagePath . '/*.json') ?: [];
        $now = time();
        $valid = 0;
        $expired = 0;

        foreach ($files as $file) {
            if (!is_readable($file)) {
                continue;
            }

            $content = file_get_contents($file);
            if ($content === false) {
                continue;
            }

            $data = json_decode($content, true);
            if ($data) {
                if ($now > ($data['expire_time'] ?? 0)) {
                    $expired++;
                } else {
                    $valid++;
                }
            }
        }

        return [
            'total_files' => count($files),
            'valid_tokens' => $valid,
            'expired_tokens' => $expired,
            'storage_path' => $this->storagePath
        ];
    }
}
