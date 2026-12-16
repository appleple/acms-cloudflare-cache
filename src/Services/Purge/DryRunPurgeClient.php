<?php

namespace Acms\Plugins\CloudflareCache\Services\Purge;

/**
 * API を呼ばず、送信内容をログに出すだけのクライアント（dry-run・導入時の動作確認用）
 */
class DryRunPurgeClient implements PurgeClientInterface
{
    public function purgeTags(array $tags): bool
    {
        $this->log('Cloudflare Cache (dry-run): タグを削除します', ['tags' => $tags]);
        return true;
    }

    public function purgeHosts(array $hosts): bool
    {
        $this->log('Cloudflare Cache (dry-run): ホスト名を削除します', ['hosts' => $hosts]);
        return true;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $message, array $context): void
    {
        // スタンダードエディションでは info は保存されないため notice で残す
        if (class_exists('AcmsLogger')) {
            \AcmsLogger::notice($message, $context);
        }
    }
}
