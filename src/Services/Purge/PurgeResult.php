<?php

namespace Acms\Plugins\CloudflareCache\Services\Purge;

/**
 * パージの結果
 *
 * Cloudflare の 200 応答は「受け付けた」という意味で、削除が終わったことの保証ではない（公式ドキュメントの記載）。
 */
final class PurgeResult
{
    public function __construct(
        public readonly bool $success,
        public readonly int $status = 0,
        public readonly string $message = ''
    ) {
    }

    public static function ok(int $status = 200): self
    {
        return new self(true, $status);
    }

    public static function failure(int $status, string $message): self
    {
        return new self(false, $status, $message);
    }

    /**
     * 回数制限（429）で受け付けられなかったか
     */
    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }
}
