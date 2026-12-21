<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit\Services\Header;

use Acms\Plugins\CloudflareCache\Services\Config;
use Acms\Plugins\CloudflareCache\Services\Header\CacheHeaderRewriter;
use Acms\Plugins\CloudflareCache\Services\Header\CloudflareHeaderBuilder;
use Acms\Services\Container;
use Acms\Services\Response\Emitter;
use Acms\Services\Response\HeaderBuilder;
use Acms\TestingFramework\TestCase;

class CacheHeaderRewriterTest extends TestCase
{
    private const CACHEABLE = ['Cache-Control: public, max-age=0, s-maxage=600', 'Last-Modified: x'];

    private function createRewriter(
        bool $credentialed = true,
        string $mode = Config::MODE_ENTRY,
        bool $headerControl = true,
        ?int $entryTtl = null,
        ?int $defaultTtl = null,
        string $tagPrefix = ''
    ): CacheHeaderRewriter {
        return new CacheHeaderRewriter(new Config(
            $credentialed ? 'token' : '',
            $credentialed ? 'zone' : '',
            $mode,
            [],
            $tagPrefix,
            false,
            $headerControl,
            $entryTtl,
            $defaultTtl
        ));
    }

    public function testRewrite_s_maxageをCDN専用ヘッダーに移しCacheTagを付ける(): void
    {
        $this->assertSame(
            ['cacheControl' => 'public, max-age=0', 'cdnCacheControl' => 'max-age=600', 'cacheTag' => 'bid-1,eid-2'],
            $this->createRewriter()->rewrite(self::CACHEABLE, 1, 2)
        );
    }

    public function testRewrite_エントリー詳細とそれ以外でTTLを分ける(): void
    {
        $rewriter = $this->createRewriter(entryTtl: 86400, defaultTtl: 300);

        $this->assertSame('max-age=86400', $rewriter->rewrite(self::CACHEABLE, 1, 52502)['cdnCacheControl'] ?? null);
        $this->assertSame('max-age=300', $rewriter->rewrite(self::CACHEABLE, 1, 0)['cdnCacheControl'] ?? null);
    }

    public function testRewrite_TTL未設定なら本体のs_maxageのまま(): void
    {
        $this->assertSame('max-age=600', $this->createRewriter()->rewrite(self::CACHEABLE, 1, 52502)['cdnCacheControl'] ?? null);
    }

    public function testRewrite_no_storeやs_maxageのない応答には触れない(): void
    {
        $rewriter = $this->createRewriter(entryTtl: 86400);

        $this->assertNull($rewriter->rewrite(['Cache-Control: no-store, max-age=0'], 1, 2));
        $this->assertNull($rewriter->rewrite(['Cache-Control: public, max-age=0'], 1, 2));
        $this->assertNull($rewriter->rewrite(['Content-Type: text/html'], 1, 2));
    }

    public function testRewrite_ヘッダー制御オフでもCacheTagだけは付ける(): void
    {
        $this->assertSame(
            ['cacheControl' => null, 'cdnCacheControl' => null, 'cacheTag' => 'bid-1,eid-2'],
            $this->createRewriter(headerControl: false)->rewrite(self::CACHEABLE, 1, 2)
        );
    }

    public function testRewrite_資格情報がないか自動パージオフならCacheTagを付けない(): void
    {
        $this->assertNull($this->createRewriter(credentialed: false)->rewrite(self::CACHEABLE, 1, 2)['cacheTag'] ?? null);
        $this->assertNull($this->createRewriter(mode: Config::MODE_OFF)->rewrite(self::CACHEABLE, 1, 2)['cacheTag'] ?? null);
    }

    public function testBuildTags_接頭辞を付けエントリーがなければブログタグのみ(): void
    {
        $rewriter = $this->createRewriter(tagPrefix: 'site-a-');

        $this->assertSame(['site-a-bid-1', 'site-a-eid-2'], $rewriter->buildTags(1, 2));
        $this->assertSame(['site-a-bid-1'], $rewriter->buildTags(1, 0));
    }

    public function testRegister_書き換えることがない設定なら登録しない(): void
    {
        $container = $this->createContainer();

        $this->assertFalse($this->createRewriter(credentialed: false, headerControl: false)->register($container));
        $this->assertNotInstanceOf(CloudflareHeaderBuilder::class, $container->make('response.header-builder'));
    }

    public function testRegister_HeaderBuilderを包み解決済みのEmitterも作り直させる(): void
    {
        $container = $this->createContainer();
        $before = $container->make('response');

        $this->assertTrue($this->createRewriter()->register($container));

        $this->assertInstanceOf(CloudflareHeaderBuilder::class, $container->make('response.header-builder'));
        $after = $container->make('response');
        $this->assertInstanceOf(Emitter::class, $after);
        $this->assertNotSame($before, $after);
        $this->assertInstanceOf(
            CloudflareHeaderBuilder::class,
            (new \ReflectionProperty(Emitter::class, 'headerBuilder'))->getValue($after)
        );
    }

    public function testTransform_s_maxageをCDN専用ヘッダーに移しCacheTagを付ける(): void
    {
        $this->assertSame(
            [
                'Cache-Control: public, max-age=0',
                'Last-Modified: x',
                'Cloudflare-CDN-Cache-Control: max-age=86400',
                'Cache-Tag: bid-1,eid-2',
            ],
            $this->createRewriter(entryTtl: 86400)->transform(self::CACHEABLE, 1, 2)
        );
    }

    public function testTransform_no_storeの応答にはCDN専用ヘッダーでもno_storeを付ける(): void
    {
        $noStore = ['Cache-Control: no-store, max-age=0', 'Pragma: no-cache', 'Expires: 0'];

        $this->assertSame(
            [...$noStore, 'Cloudflare-CDN-Cache-Control: no-store'],
            $this->createRewriter()->transform($noStore, 1, 2)
        );
        // ヘッダー制御がオフなら CDN 専用ヘッダーを送っていないので付けない
        $this->assertSame($noStore, $this->createRewriter(headerControl: false)->transform($noStore, 1, 2));
    }

    public function testTransform_空配列やキャッシュ可でない応答はそのまま返す(): void
    {
        $rewriter = $this->createRewriter();

        $this->assertSame([], $rewriter->transform([], 1, 2));
        $this->assertSame(['Cache-Control: public, max-age=0'], $rewriter->transform(['Cache-Control: public, max-age=0'], 1, 2));
    }

    public function testTransform_書き換え済みのヘッダーを再度通しても変わらない(): void
    {
        $rewriter = $this->createRewriter(headerControl: true, credentialed: false);
        $once = $rewriter->transform(self::CACHEABLE, 1, 2);

        $this->assertSame($once, $rewriter->transform($once, 1, 2));
    }

    private function createContainer(): Container
    {
        $container = new Container();
        $container->singleton('response.header-builder', static fn () => new HeaderBuilder());
        $container->singleton('response', static function () use ($container): Emitter {
            $headerBuilder = $container->make('response.header-builder');
            assert($headerBuilder instanceof HeaderBuilder);
            return new Emitter($headerBuilder);
        });
        return $container;
    }

    public function testRewrite_ブラウザにもキャッシュさせる設定ではCacheControlを変えずCDN専用ヘッダーだけ付ける(): void
    {
        $rewriter = $this->createRewriter(entryTtl: 86400);

        $this->assertSame(
            ['cacheControl' => null, 'cdnCacheControl' => 'max-age=86400', 'cacheTag' => 'bid-1,eid-2'],
            $rewriter->rewrite(['Cache-Control: public, max-age=600'], 1, 2)
        );
        $this->assertSame('max-age=600', $rewriter->rewrite(['Cache-Control: public, max-age=600'], 1, 0)['cdnCacheControl'] ?? null);
    }
}
