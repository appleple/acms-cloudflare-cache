<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit\Services\Header;

use Acms\Plugins\CloudflareCache\Services\Header\CacheHeaderRewriter;
use Acms\TestingFramework\TestCase;

class CacheHeaderRewriterTest extends TestCase
{
    private const CACHEABLE = ['Cache-Control: public, max-age=0, s-maxage=600', 'Last-Modified: x'];

    public function testRewrite_s_maxageをCDN専用ヘッダーに移す(): void
    {
        $this->assertSame(
            ['cacheControl' => 'public, max-age=0', 'cdnCacheControl' => 'max-age=600'],
            (new CacheHeaderRewriter())->rewrite(self::CACHEABLE, 0)
        );
    }

    public function testRewrite_エントリー詳細だけTTLを変える(): void
    {
        $rewriter = new CacheHeaderRewriter(86400, null);

        $this->assertSame('max-age=86400', $rewriter->rewrite(self::CACHEABLE, 52502)['cdnCacheControl'] ?? null);
        $this->assertSame('max-age=600', $rewriter->rewrite(self::CACHEABLE, 0)['cdnCacheControl'] ?? null);
    }

    public function testRewrite_それ以外のTTLも変えられる(): void
    {
        $this->assertSame('max-age=300', (new CacheHeaderRewriter(86400, 300))->rewrite(self::CACHEABLE, 0)['cdnCacheControl'] ?? null);
    }

    public function testRewrite_no_storeの応答には触れない(): void
    {
        $rewriter = new CacheHeaderRewriter(86400, 300);

        $this->assertNull($rewriter->rewrite(['Cache-Control: no-store, max-age=0'], 52502));
        $this->assertNull($rewriter->rewrite(['Cache-Control: public, max-age=3600'], 52502), 's-maxage がない応答も対象外');
        $this->assertNull($rewriter->rewrite(['Content-Type: text/html'], 52502), 'Cache-Control がない応答も対象外');
    }
}
