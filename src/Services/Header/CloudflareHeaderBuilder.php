<?php

namespace Acms\Plugins\CloudflareCache\Services\Header;

use Acms\Services\Response\HeaderBuilder;

/**
 * 本体の HeaderBuilder（'response.header-builder'）を包み、組み立てたキャッシュヘッダーを Cloudflare 向けに書き換える
 *
 * Emitter のコンストラクタが HeaderBuilder 型を要求するため継承しているが、処理は元の実装（$inner）に任せ、
 * 戻り値のヘッダー配列だけを書き換える（他の拡張アプリが先に包んでいても、その結果に対して書き換える）。
 *
 * - resolveClientCacheHeaders(): 通常の表示（Response::clientCacheHeader()）
 * - resolvePageCacheHitHeaders(): ページキャッシュから返す場合（CSRF トークンを埋め込むときの no-store への上書きも含む）
 * - buildCacheableHeaders(): 非推奨の Common::buildCacheableHeaders() を直接使う拡張アプリ向け
 */
class CloudflareHeaderBuilder extends HeaderBuilder
{
    public function __construct(private HeaderBuilder $inner, private CacheHeaderRewriter $rewriter)
    {
    }

    public function isPostSizeExceeded(string $requestMethod, ?int $contentLength, int $postMaxBytes): bool
    {
        return $this->inner->isPostSizeExceeded($requestMethod, $contentLength, $postMaxBytes);
    }

    public function resolveClientCacheHeaders(bool $noCache = false): array
    {
        return $this->transform($this->inner->resolveClientCacheHeaders($noCache));
    }

    public function resolvePageCacheHitHeaders(int $cacheCreatedAt, bool $isSessionDependent): array
    {
        return $this->transform($this->inner->resolvePageCacheHitHeaders($cacheCreatedAt, $isSessionDependent));
    }

    public function canRespondNotModified(string $ifModifiedSince, int $cacheCreatedAt, bool $isSessionDependent): bool
    {
        return $this->inner->canRespondNotModified($ifModifiedSince, $cacheCreatedAt, $isSessionDependent);
    }

    public function buildCacheableHeaders(int $cacheExpireClient, ?int $lastModifiedTime = null): array
    {
        // 本体は resolve*() の内部（$inner 側）から呼ぶため、ここを通るのは非推奨の Common::buildCacheableHeaders() などを
        // 直接使う拡張アプリだけ。その戻り値も書き換える（書き換え済みのヘッダーを再度通しても変わらない）
        return $this->transform($this->inner->buildCacheableHeaders($cacheExpireClient, $lastModifiedTime));
    }

    /**
     * @param string[] $headers
     * @return string[]
     */
    private function transform(array $headers): array
    {
        try {
            $blogId = defined('BID') ? BID : 0;
            $entryId = defined('EID') ? (int) EID : 0;
            return $this->rewriter->transform($headers, $blogId, $entryId);
        } catch (\Throwable $e) {
            // 書き換えに失敗しても、本体の組み立てたヘッダーで応答する
            return $headers;
        }
    }
}
