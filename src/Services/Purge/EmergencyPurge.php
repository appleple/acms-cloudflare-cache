<?php

namespace Acms\Plugins\CloudflareCache\Services\Purge;

use Acms\Plugins\CloudflareCache\Services\Config;
use Acms\Plugins\CloudflareCache\Services\Site\SiteMap;

/**
 * 管理画面からの緊急パージ
 *
 * | 対象 | ルートブログの画面 | 子ブログの画面 |
 * |---|---|---|
 * | サイト全体（全ブログのホスト名＋追加のホスト名） | ○ | × |
 * | このブログ（ドメイン直下ならホスト名、サブディレクトリならプレフィックス） | ○ | ○ |
 *
 * 実行できるのは、その画面のブログの管理者だけ（POST モジュールで確かめる）。
 * サイト全体はルートブログの画面からだけ実行できる（ルートブログの管理者が子ブログの画面を開いていても出さない）。
 * ブログ単位の削除は、そのブログの管理画面から実行する（ほかのブログを選んで消す機能は持たない）。
 */
class EmergencyPurge
{
    public const TARGET_SITE = 'site';
    public const TARGET_BLOG = 'blog';

    public function __construct(
        private Config $config,
        private PurgeGateway $gateway,
        private SiteMap $siteMap,
        private ?FailureNotice $failureNotice = null
    ) {
    }

    /**
     * @param bool $isRootBlog ルートブログの画面からの実行か（サイト全体はこのときだけ）
     * @param int $currentBlogId 管理画面を開いているブログ（ブログ単位ではこのブログを消す）
     * @return array{success: bool, message: string}
     */
    public function run(string $target, bool $isRootBlog, int $currentBlogId): array
    {
        if (!$this->config->isCredentialed()) {
            return $this->result(false, '.env に CLOUDFLARE_API_TOKEN と CLOUDFLARE_ZONE_ID が設定されていません');
        }

        if ($target === self::TARGET_SITE) {
            if (!$isRootBlog) {
                return $this->result(false, 'サイト全体のキャッシュの削除は、ルートブログの管理画面からだけ実行できます');
            }
            $hosts = $this->siteMap->siteHosts();
            if ($hosts === []) {
                return $this->result(false, '削除するホスト名が見つかりませんでした');
            }
            $result = $this->gateway->purgeHosts($hosts);
            if ($result->success) {
                // サイト全体を消したので、それまでの未反映の記録は不要になる
                $this->failureNotice?->clear();
                return $this->result(true, implode(', ', $hosts) . ' のキャッシュの削除を依頼しました' . $this->doneNote());
            }
            return $this->result(false, 'サイト全体のキャッシュの削除に失敗しました: ' . $this->describe($result));
        }

        if ($target === self::TARGET_BLOG) {
            $scope = $this->siteMap->blogTarget($currentBlogId);
            if ($scope === null) {
                return $this->result(false, 'ブログが見つかりませんでした');
            }
            $result = $scope['type'] === 'host'
                ? $this->gateway->purgeHosts([$scope['value']])
                : $this->gateway->purgePrefixes([$scope['value']]);
            if ($result->success) {
                return $this->result(true, $scope['value'] . ' のキャッシュの削除を依頼しました' . $this->doneNote());
            }
            return $this->result(false, 'このブログのキャッシュの削除に失敗しました: ' . $this->describe($result));
        }

        return $this->result(false, '削除の対象が指定されていません');
    }

    private function describe(PurgeResult $result): string
    {
        $prefix = $result->isRateLimited() ? '回数制限にかかりました。しばらく待ってから再度実行してください。' : '';
        return $prefix . ($result->message !== '' ? $result->message : 'HTTP ' . $result->status);
    }

    private function doneNote(): string
    {
        return $this->config->isDryRun() ? '（dry-run のため実際には送っていません）' : '。反映まで数秒かかることがあります';
    }

    /**
     * @return array{success: bool, message: string}
     */
    private function result(bool $success, string $message): array
    {
        return ['success' => $success, 'message' => $message];
    }
}
