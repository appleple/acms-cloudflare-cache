<?php

namespace Acms\Plugins\CloudflareCache\Services\Purge;

/**
 * API を呼ばず、送信内容をログに出すだけのクライアント（dry-run・導入時の動作確認用）
 */
class DryRunPurgeClient implements PurgeClientInterface
{
    public function purgeTags(array $tags): PurgeResult
    {
        return $this->log('タグ', ['tags' => $tags]);
    }

    public function purgeHosts(array $hosts): PurgeResult
    {
        return $this->log('ホスト名', ['hosts' => $hosts]);
    }

    public function purgePrefixes(array $prefixes): PurgeResult
    {
        return $this->log('プレフィックス', ['prefixes' => $prefixes]);
    }

    public function purgeUrls(array $urls): PurgeResult
    {
        return $this->log('URL', ['urls' => $urls]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $kind, array $context): PurgeResult
    {
        // スタンダードエディションでは info は保存されないため notice で残す
        if (class_exists('AcmsLogger')) {
            \AcmsLogger::notice('Cloudflare Cache (dry-run): ' . $kind . 'を指定して削除します', $context);
        }
        return PurgeResult::ok();
    }
}
