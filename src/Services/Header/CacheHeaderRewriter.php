<?php

namespace Acms\Plugins\CloudflareCache\Services\Header;

/**
 * 本体が「共有キャッシュに載せてよい」と判断した応答のキャッシュヘッダーを、Cloudflare 向けに書き換える
 *
 * 試作（PoC）。header_register_callback() でヘッダー送出の直前に呼ばれ、本体の処理順や版に依存せずに書き換える。
 *
 * - 対象は Cache-Control に public と s-maxage がある応答だけ（本体が 200・非 POST・非ログイン・
 *   セッション非依存と判断したもの）。no-store の応答（ログイン中・フォーム・404 など）には触れない
 * - s-maxage を Cache-Control から外し（XServer の Xアクセラレータ等にキャッシュさせない）、
 *   Cloudflare 専用の Cloudflare-CDN-Cache-Control に移す
 * - エントリー詳細ページ（EID あり）だけ、CDN の TTL を別の値にできる
 */
class CacheHeaderRewriter
{
    /**
     * @param int|null $entryTtl エントリー詳細ページの CDN TTL（秒）。null なら本体の s-maxage のまま
     * @param int|null $defaultTtl それ以外のページの CDN TTL（秒）。null なら本体の s-maxage のまま
     */
    public function __construct(
        private ?int $entryTtl = null,
        private ?int $defaultTtl = null
    ) {
    }

    /**
     * header_register_callback() に登録する
     */
    public function register(): bool
    {
        return header_register_callback(function (): void {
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
        $entryId = defined('EID') ? (int) EID : 0;
        $result = $this->rewrite(headers_list(), $entryId);
        if ($result === null) {
            return;
        }
        header_remove('Cache-Control');
        header('Cache-Control: ' . $result['cacheControl']);
        header('Cloudflare-CDN-Cache-Control: ' . $result['cdnCacheControl']);
        // PoC 確認用（.htaccess の付け替えと区別するため）。本実装では外す
        header('X-Cf-Cache-Rewriter: ' . $result['cdnCacheControl'] . '; eid=' . $entryId);
    }

    /**
     * 書き換え後のヘッダー値を求める（純粋関数）
     *
     * @param string[] $headers headers_list() の結果
     * @return array{cacheControl: string, cdnCacheControl: string}|null 書き換えないときは null
     */
    public function rewrite(array $headers, int $entryId): ?array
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
        $rest = [];
        foreach ($directives as $directive) {
            if (preg_match('/^s-maxage=(\d+)$/', $directive, $m) === 1) {
                $sMaxAge = (int) $m[1];
                continue;
            }
            $rest[] = $directive;
        }
        if ($sMaxAge === null) {
            return null;
        }
        $ttl = $entryId > 0 ? ($this->entryTtl ?? $sMaxAge) : ($this->defaultTtl ?? $sMaxAge);
        return [
            'cacheControl' => implode(', ', $rest),
            'cdnCacheControl' => 'max-age=' . $ttl,
        ];
    }
}
