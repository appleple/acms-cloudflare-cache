<?php

namespace Acms\Plugins\CloudflareCache\Services\Purge;

/**
 * Cloudflare のキャッシュを削除するクライアント
 *
 * 実装: CloudflareApiClient（Cloudflare API）/ DryRunPurgeClient（ログのみ）
 * 1 回に渡せるのはいずれも最大 100 件（Cloudflare API の上限）。
 */
interface PurgeClientInterface
{
    public const MAX_ITEMS_PER_REQUEST = 100;

    /**
     * Cache-Tag 指定で削除する
     *
     * @param string[] $tags
     */
    public function purgeTags(array $tags): PurgeResult;

    /**
     * ホスト名指定で削除する（全削除・緊急パージ用）
     *
     * @param string[] $hosts
     */
    public function purgeHosts(array $hosts): PurgeResult;

    /**
     * プレフィックス（「ホスト名/パス」）指定で削除する（サブディレクトリのブログ単位の削除用）
     *
     * @param string[] $prefixes
     */
    public function purgePrefixes(array $prefixes): PurgeResult;

    /**
     * URL 指定で削除する（緊急パージ・429 時の代替用）
     *
     * @param string[] $urls
     */
    public function purgeUrls(array $urls): PurgeResult;
}
