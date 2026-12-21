<?php

namespace Acms\Plugins\CloudflareCache\Services\Header;

use Acms\Plugins\CloudflareCache\Services\Config;
use Acms\Services\Container;
use Acms\Services\Response\HeaderBuilder;

/**
 * 本体が「共有キャッシュに載せてよい」と判断した応答のキャッシュヘッダーを、Cloudflare 向けに書き換える
 *
 * 本体の 'response.header-builder'（HeaderBuilder）を CloudflareHeaderBuilder で包み、本体が組み立てたヘッダー配列を
 * 送出前に書き換える（通常の表示とページキャッシュから返す場合の両方が HeaderBuilder を通る）。
 * header_register_callback() は 1 リクエストに 1 つしか登録できず、本体の X-Powered-By の削除を上書きしてしまうため使わない。
 *
 * - 対象は Cache-Control に public と、s-maxage か 1 以上の max-age がある応答だけ（本体が 200・非 POST・非ログイン・
 *   セッション非依存と判断したもの）
 * - 本体の「ブラウザキャッシュ無効」をオフにした場合（public, max-age=N・s-maxage なし）は、Cache-Control はそのままにして
 *   Cloudflare-CDN-Cache-Control だけを付ける
 * - ヘッダー制御が有効なら、s-maxage を Cache-Control から外し（XServer の Xアクセラレータ等にキャッシュさせない）、
 *   Cloudflare 専用の Cloudflare-CDN-Cache-Control に移す。エントリー詳細（EID あり）だけ TTL を変えられる
 * - ヘッダー制御が有効なら、no-store の応答には Cloudflare-CDN-Cache-Control: no-store を付ける（ページキャッシュから返す際に
 *   CSRF トークンのため no-store で上書きされた場合も、先に送った Cloudflare-CDN-Cache-Control を残さない）
 * - 自動パージが有効なら、Cache-Tag（bid-N / eid-N）を付ける。Cloudflare はこのヘッダーを訪問者に返さない
 */
class CacheHeaderRewriter
{
    public const CONTAINER_OWNER = 'CloudflareCache';

    private const HEADER_BUILDER = 'response.header-builder';

    private const RESPONSE = 'response';

    public function __construct(private Config $config)
    {
    }

    /**
     * 本体の HeaderBuilder を CloudflareHeaderBuilder で包む（書き換えることがない設定なら何もしない）
     */
    public function register(Container $container): bool
    {
        if (!$this->config->isHeaderControl() && !$this->config->shouldTagResponses()) {
            return false;
        }
        if (!$container->exists(self::HEADER_BUILDER)) {
            return false;
        }
        $container->extend(self::HEADER_BUILDER, function (object $inner): object {
            return $inner instanceof HeaderBuilder ? new CloudflareHeaderBuilder($inner, $this) : $inner;
        }, ['owner' => self::CONTAINER_OWNER]);
        // プラグインの初期化より前に Emitter（'response'）が解決済みだと、包む前の HeaderBuilder を持ったままになるため作り直させる
        if ($container->exists(self::RESPONSE)) {
            $container->forgetInstance(self::RESPONSE);
        }
        return true;
    }

    /**
     * 本体が組み立てたヘッダー配列を書き換える（純粋関数）
     *
     * @param string[] $headers 'Name: value' 形式のヘッダー
     * @return string[]
     */
    public function transform(array $headers, int $blogId, int $entryId): array
    {
        if ($this->isNoStore($headers)) {
            if ($this->config->isHeaderControl()) {
                $headers[] = 'Cloudflare-CDN-Cache-Control: no-store';
            }
            return $headers;
        }
        $result = $this->rewrite($headers, $blogId, $entryId);
        if ($result === null) {
            return $headers;
        }
        if ($result['cacheControl'] !== null) {
            foreach ($headers as $i => $header) {
                if (stripos($header, 'Cache-Control:') === 0) {
                    $headers[$i] = 'Cache-Control: ' . $result['cacheControl'];
                }
            }
        }
        if ($result['cdnCacheControl'] !== null) {
            $headers[] = 'Cloudflare-CDN-Cache-Control: ' . $result['cdnCacheControl'];
        }
        if ($result['cacheTag'] !== null) {
            $headers[] = 'Cache-Tag: ' . $result['cacheTag'];
        }
        return array_values($headers);
    }

    /**
     * @param string[] $headers
     */
    private function isNoStore(array $headers): bool
    {
        foreach ($headers as $header) {
            if (stripos($header, 'Cache-Control:') !== 0) {
                continue;
            }
            $directives = array_map('trim', explode(',', strtolower(substr($header, strlen('Cache-Control:')))));
            if (in_array('no-store', $directives, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 書き換え後のヘッダー値を求める（純粋関数）
     *
     * @param string[] $headers 'Name: value' 形式のヘッダー
     * @return array{cacheControl: string|null, cdnCacheControl: string|null, cacheTag: string|null}|null
     *   キャッシュ可の応答でないときは null。各値が null のヘッダーは変更しない
     */
    public function rewrite(array $headers, int $blogId, int $entryId): ?array
    {
        $cacheControl = null;
        foreach ($headers as $header) {
            if (stripos($header, 'Cache-Control:') === 0) {
                $cacheControl = trim(substr($header, strlen('Cache-Control:')));
            }
        }
        if ($cacheControl === null) {
            return null;
        }
        $directives = array_map('trim', explode(',', strtolower($cacheControl)));
        if (!in_array('public', $directives, true)) {
            return null;
        }
        $sMaxAge = null;
        $maxAge = null;
        $rest = [];
        foreach ($directives as $directive) {
            if (preg_match('/^s-maxage=(\d+)$/', $directive, $m) === 1) {
                $sMaxAge = (int) $m[1];
                continue;
            }
            if (preg_match('/^max-age=(\d+)$/', $directive, $m) === 1) {
                $maxAge = (int) $m[1];
            }
            $rest[] = $directive;
        }
        // 本体の「ブラウザキャッシュ無効」がオン（既定）: public, max-age=0, s-maxage=N → s-maxage を CDN 専用ヘッダーへ移す
        // オフ: public, max-age=N（s-maxage なし）→ ブラウザにもキャッシュさせる設定なので Cache-Control はそのまま
        $baseTtl = $sMaxAge ?? ($maxAge !== null && $maxAge > 0 ? $maxAge : null);
        if ($baseTtl === null) {
            return null;
        }

        $result = ['cacheControl' => null, 'cdnCacheControl' => null, 'cacheTag' => null];
        if ($this->config->isHeaderControl()) {
            $ttl = $entryId > 0 ? ($this->config->entryTtl() ?? $baseTtl) : ($this->config->defaultTtl() ?? $baseTtl);
            if ($sMaxAge !== null) {
                $result['cacheControl'] = implode(', ', $rest);
            }
            $result['cdnCacheControl'] = 'max-age=' . $ttl;
        }
        if ($this->config->shouldTagResponses() && $blogId > 0) {
            $result['cacheTag'] = implode(',', $this->buildTags($blogId, $entryId));
        }
        return $result;
    }

    /**
     * レスポンスに付けるキャッシュタグ（本体の Common::saveCache() がページキャッシュに付けるタグと同じ体系）
     *
     * 自動パージが「エントリーのみ」でも bid-N を付ける（後から「すべて」に切り替えても使えるように）
     *
     * @return string[]
     */
    public function buildTags(int $blogId, int $entryId): array
    {
        $prefix = $this->config->tagPrefix();
        $tags = [$prefix . 'bid-' . $blogId];
        if ($entryId > 0) {
            $tags[] = $prefix . 'eid-' . $entryId;
        }
        return $tags;
    }
}
