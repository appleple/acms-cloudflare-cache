<?php

namespace Acms\Plugins\CloudflareCache\Services\Header;

use Acms\Plugins\CloudflareCache\Services\Config;

/**
 * 本体が「共有キャッシュに載せてよい」と判断した応答のキャッシュヘッダーを、Cloudflare 向けに書き換える
 *
 * header_register_callback() でヘッダー送出の直前に呼ばれるため、本体の処理順や版
 * （通常の表示・ページキャッシュから返す場合）に依存せずに書き換えられる。Hook を使わないので HOOK_ENABLE も不要。
 *
 * - 対象は Cache-Control に public と、s-maxage か 1 以上の max-age がある応答だけ（本体が 200・非 POST・非ログイン・
 *   セッション非依存と判断したもの）。no-store の応答（ログイン中・フォーム・404 など）には触れない
 * - 本体の「ブラウザキャッシュ無効」をオフにした場合（public, max-age=N・s-maxage なし）は、Cache-Control はそのままにして
 *   Cloudflare-CDN-Cache-Control だけを付ける
 * - ヘッダー制御が有効なら、s-maxage を Cache-Control から外し（XServer の Xアクセラレータ等にキャッシュさせない）、
 *   Cloudflare 専用の Cloudflare-CDN-Cache-Control に移す。エントリー詳細（EID あり）だけ TTL を変えられる
 * - 自動パージが有効なら、Cache-Tag（bid-N / eid-N）を付ける。Cloudflare はこのヘッダーを訪問者に返さない
 */
class CacheHeaderRewriter
{
    public function __construct(private Config $config)
    {
    }

    /**
     * header_register_callback() に登録する（書き換えることがない設定なら登録しない）
     *
     * header_register_callback() は 1 リクエストに 1 つしか登録できず、本体が Application::setConstant() で登録した
     * コールバック（X-Powered-By の削除）を置き換えてしまう。そのため、本体の処理をここで引き継ぐ
     */
    public function register(): bool
    {
        if (!$this->config->isHeaderControl() && !$this->config->shouldTagResponses()) {
            return false;
        }
        return header_register_callback(function (): void {
            // 本体のコールバックの処理（書き換えの対象外や例外のときも消すため、書き換えより前に行う）
            header_remove('X-Powered-By');
            try {
                $this->apply();
            } catch (\Throwable $e) {
                // ヘッダー送出の直前のため、失敗しても本体の応答はそのまま返す
            }
        });
    }

    /**
     * 送出予定のヘッダーを書き換える
     */
    public function apply(): void
    {
        $blogId = defined('BID') ? BID : 0;
        $entryId = defined('EID') ? (int) EID : 0;
        $result = $this->rewrite(headers_list(), $blogId, $entryId);
        if ($result === null) {
            return;
        }
        if ($result['cacheControl'] !== null) {
            header_remove('Cache-Control');
            header('Cache-Control: ' . $result['cacheControl']);
        }
        if ($result['cdnCacheControl'] !== null) {
            header('Cloudflare-CDN-Cache-Control: ' . $result['cdnCacheControl']);
        }
        if ($result['cacheTag'] !== null) {
            header('Cache-Tag: ' . $result['cacheTag']);
        }
    }

    /**
     * 書き換え後のヘッダー値を求める（純粋関数）
     *
     * @param string[] $headers headers_list() の結果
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
