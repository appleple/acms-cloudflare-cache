<?php

namespace Acms\Plugins\CloudflareCache\Services\Purge;

/**
 * Cloudflare のキャッシュを削除するクライアント
 *
 * 実装: DryRunPurgeClient（ログのみ）。Cloudflare API を呼ぶ実装と
 * レート制限（429）時の保存・再送は次の実装段階で追加する（docs/requirements.md 4.4）。
 */
interface PurgeClientInterface
{
    /**
     * Cache-Tag 指定で削除する（1 リクエスト最大 100 件）
     *
     * @param string[] $tags
     */
    public function purgeTags(array $tags): bool;

    /**
     * ホスト名指定で削除する（ページキャッシュ全削除・緊急パージ用）
     *
     * @param string[] $hosts
     */
    public function purgeHosts(array $hosts): bool;
}
