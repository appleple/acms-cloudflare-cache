<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit\Services\Header;

use Acms\Plugins\CloudflareCache\Services\Config;
use Acms\Plugins\CloudflareCache\Services\Header\CacheHeaderRewriter;
use Acms\Plugins\CloudflareCache\Services\Header\CloudflareHeaderBuilder;
use Acms\Services\Response\HeaderBuilder;
use Acms\TestingFramework\TestCase;

class CloudflareHeaderBuilderTest extends TestCase
{
    private function createBuilder(HeaderBuilder $inner): CloudflareHeaderBuilder
    {
        return new CloudflareHeaderBuilder(
            $inner,
            new CacheHeaderRewriter(new Config('', '', Config::MODE_ENTRY, [], '', false, true, null, 300))
        );
    }

    private function createInner(): HeaderBuilder
    {
        return new class extends HeaderBuilder {
            public function resolveClientCacheHeaders(bool $noCache = false): array
            {
                return $noCache
                    ? ['Cache-Control: no-store, max-age=0']
                    : ['Cache-Control: public, max-age=0, s-maxage=600'];
            }

            public function resolvePageCacheHitHeaders(int $cacheCreatedAt, bool $isSessionDependent): array
            {
                return $isSessionDependent
                    ? ['Cache-Control: no-store, max-age=0']
                    : ['Cache-Control: public, max-age=0, s-maxage=600', 'Last-Modified: x'];
            }

            public function canRespondNotModified(string $ifModifiedSince, int $cacheCreatedAt, bool $isSessionDependent): bool
            {
                return $ifModifiedSince === 'yes';
            }
        };
    }

    public function test通常の表示のヘッダーを書き換える(): void
    {
        $builder = $this->createBuilder($this->createInner());

        $this->assertSame(
            ['Cache-Control: public, max-age=0', 'Cloudflare-CDN-Cache-Control: max-age=300'],
            $builder->resolveClientCacheHeaders()
        );
        $this->assertSame(
            ['Cache-Control: no-store, max-age=0', 'Cloudflare-CDN-Cache-Control: no-store'],
            $builder->resolveClientCacheHeaders(true)
        );
    }

    public function testページキャッシュから返すときのヘッダーを書き換える(): void
    {
        $builder = $this->createBuilder($this->createInner());

        $this->assertSame(
            ['Cache-Control: public, max-age=0', 'Last-Modified: x', 'Cloudflare-CDN-Cache-Control: max-age=300'],
            $builder->resolvePageCacheHitHeaders(1, false)
        );
        // CSRF トークンを埋め込むときの no-store への上書きで、先に送った CDN 専用ヘッダーも no-store に上書きする
        $this->assertSame(
            ['Cache-Control: no-store, max-age=0', 'Cloudflare-CDN-Cache-Control: no-store'],
            $builder->resolvePageCacheHitHeaders(1, true)
        );
    }

    public function test非推奨のbuildCacheableHeadersを直接使う場合も書き換える(): void
    {
        $inner = new class extends HeaderBuilder {
            public function buildCacheableHeaders(int $cacheExpireClient, ?int $lastModifiedTime = null): array
            {
                return ['Cache-Control: public, max-age=0, s-maxage=' . $cacheExpireClient];
            }
        };

        $this->assertSame(
            ['Cache-Control: public, max-age=0', 'Cloudflare-CDN-Cache-Control: max-age=300'],
            $this->createBuilder($inner)->buildCacheableHeaders(600)
        );
    }

    public function test判定系のメソッドは元の実装に任せる(): void
    {
        $builder = $this->createBuilder($this->createInner());

        $this->assertTrue($builder->canRespondNotModified('yes', 1, false));
        $this->assertFalse($builder->canRespondNotModified('no', 1, false));
        $this->assertTrue($builder->isPostSizeExceeded('POST', 200, 100));
    }
}
