<?php

namespace Acms\Plugins\CloudflareCache\Services\Purge;

/**
 * 反映できなかったパージを記録し、管理画面に「未反映のパージがあります」と表示するための小さな保存先
 *
 * 直近 1 件だけを JSON ファイルで持つ（独自テーブルは作らない）。緊急パージが成功したら消す。
 * 置き場所は外から読めないディレクトリ（本体の storage/、なければ cache/）にする。
 */
class FailureNotice
{
    /**
     * 記録に残す対象の件数の上限（ファイルが大きくならないように）
     */
    private const MAX_ITEMS = 20;

    public function __construct(private string $path)
    {
    }

    /**
     * 本体の storage/（3.2.42 以降の配布物にある、外から読めないディレクトリ）か、なければ cache/ に置く
     */
    public static function createDefault(): self
    {
        $dir = defined('SCRIPT_DIR') && is_dir(SCRIPT_DIR . 'storage') ? SCRIPT_DIR . 'storage/' : (defined('CACHE_DIR') ? CACHE_DIR : sys_get_temp_dir() . '/');
        return new self(rtrim($dir, '/') . '/cloudflare-cache-failure.json');
    }

    /**
     * @param string[] $items
     */
    public function record(string $kind, array $items, PurgeResult $result): void
    {
        $data = [
            'datetime' => date('Y-m-d H:i:s'),
            'kind' => $kind,
            'items' => array_slice(array_values($items), 0, self::MAX_ITEMS),
            'count' => count($items),
            'status' => $result->status,
            'message' => $result->message,
        ];
        try {
            $dir = dirname($this->path);
            if (!is_dir($dir) || !is_writable($dir)) {
                return;
            }
            file_put_contents($this->path, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        } catch (\Throwable $e) {
            // 記録できなくてもログには残っているため続行する
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function read(): ?array
    {
        if (!is_file($this->path)) {
            return null;
        }
        $json = json_decode((string) file_get_contents($this->path), true);
        if (!is_array($json)) {
            return null;
        }
        $data = [];
        foreach ($json as $key => $value) {
            $data[(string) $key] = $value;
        }
        return $data;
    }

    public function clear(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
