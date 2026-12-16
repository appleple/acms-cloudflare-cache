<?php

namespace Acms\Plugins\CloudflareCache;

use Acms\Plugins\CloudflareCache\Services\Config;

/**
 * タグパージ用に Cache-Tag レスポンスヘッダを付与する Hook
 *
 * 本体のページキャッシュに付くタグ（bid-N / eid-N）と同じ値を Cloudflare にも
 * 索引させることで、CMS 内部と同じ粒度でのタグパージを可能にする。
 * Cloudflare はこのヘッダをエッジで取り除くため、訪問者には届かない。
 * 発火には config.server.php の HOOK_ENABLE=1 が必要。
 */
class Hook
{
    public function __construct(private Config $config)
    {
    }

    /**
     * header で出力するデータを指定（キャッシュヒット時・動的レンダリング時の両方で発火）
     *
     * @param bool $cache ページキャッシュを利用した配信かどうか
     */
    public function header($cache): void
    {
        try {
            $method = $_SERVER['REQUEST_METHOD'] ?? '';
            if (!is_string($method) || strtoupper($method) !== 'GET') {
                return;
            }
            if (!defined('BID') || BID === 0) {
                return;
            }
            if (headers_sent()) {
                return;
            }
            $tags = $this->buildTags(BID, defined('EID') ? EID : null);
            header('Cache-Tag: ' . implode(',', $tags));
        } catch (\Throwable $e) {
            if (class_exists('AcmsLogger')) {
                \AcmsLogger::warning('Cloudflare Cache: Cache-Tag ヘッダの付与に失敗しました', ['message' => $e->getMessage()]);
            }
        }
    }

    /**
     * レスポンスに付与するキャッシュタグを組み立てる
     *
     * 本体の Common::saveCache() がページキャッシュに付けるタグと同じ体系にする。
     *
     * @return string[]
     */
    public function buildTags(int $blogId, ?int $entryId): array
    {
        $prefix = $this->config->tagPrefix();
        $tags = [$prefix . 'bid-' . $blogId];
        if ($entryId !== null && $entryId > 0) {
            $tags[] = $prefix . 'eid-' . $entryId;
        }
        return $tags;
    }
}
