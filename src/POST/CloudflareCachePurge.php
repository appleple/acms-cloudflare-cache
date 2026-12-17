<?php

namespace Acms\Plugins\CloudflareCache\POST;

use ACMS_POST;
use Acms\Plugins\CloudflareCache\ServiceProvider;
use Acms\Plugins\CloudflareCache\Services\Plugin;
use Acms\Plugins\CloudflareCache\Services\Purge\EmergencyPurge;
use Acms\Plugins\CloudflareCache\Services\Purge\FailureNotice;

/**
 * 緊急パージ（管理画面の設定ページから呼ぶ）
 *
 * 送信ボタンは name="ACMS_POST_CloudflareCachePurge"。CSRF の検証は本体（ACMS_POST::fire）が行う。
 * 本体は POST モジュールの権限を確かめないため、この画面のブログの管理者であることをここで確かめる。
 * - ルートブログの画面: サイト全体・このブログ
 * - 子ブログの画面: このブログだけ
 */
class CloudflareCachePurge extends ACMS_POST
{
    public function post()
    {
        if (!sessionWithAdministration()) {
            ServiceProvider::$lastPurge = ['success' => false, 'message' => 'このブログの管理者だけが実行できます'];
            return $this->Post;
        }
        try {
            $config = Plugin::config();
            $purge = new EmergencyPurge($config, Plugin::gateway($config), Plugin::siteMap(), FailureNotice::createDefault());
            ServiceProvider::$lastPurge = $purge->run(
                $this->Post->get('cloudflare_cache_purge_target'),
                BID === RBID,
                BID
            );
        } catch (\Throwable $e) {
            ServiceProvider::$lastPurge = ['success' => false, 'message' => '緊急パージの実行中にエラーが発生しました'];
            \AcmsLogger::warning('Cloudflare Cache: 緊急パージの実行中にエラーが発生しました', ['message' => $e->getMessage()]);
        }
        return $this->Post;
    }
}
