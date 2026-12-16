<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit\Services\Cache;

use Acms\Plugins\CloudflareCache\Services\Cache\CacheManagerDecorator;
use Acms\Plugins\CloudflareCache\Services\Cache\PageCacheObserver;
use Acms\Plugins\CloudflareCache\Tests\Doubles\SpyPurgeQueue;
use Acms\TestingFramework\TestCase;

class CacheManagerDecoratorTest extends TestCase
{
    /**
     * @var array<string, string|null>
     */
    private array $envBackup = [];

    private const ENV_KEYS = ['CACHE_PAGE_DRIVER'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENV_KEYS as $key) {
            $value = $_ENV[$key] ?? null;
            $this->envBackup[$key] = is_string($value) ? $value : null;
        }
        // DB 等の実ドライバに依存しないよう、ページキャッシュのドライバを無効化する
        // （driver 空文字 → NullAdapter ベースの Tag アダプタが返る）
        $_ENV['CACHE_PAGE_DRIVER'] = '';
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
        parent::tearDown();
    }

    public function testPage_デコレートされたページキャッシュを返しメモ化する(): void
    {
        $queue = new SpyPurgeQueue();
        $manager = new CacheManagerDecorator($queue);

        $page = $manager->page();

        $this->assertInstanceOf(PageCacheObserver::class, $page);
        $this->assertSame($page, $manager->page(), '2回目以降も同一インスタンスを返すこと');
    }

    public function testFlush_page指定の全削除がキューに通知される(): void
    {
        $queue = new SpyPurgeQueue();
        $manager = new CacheManagerDecorator($queue);

        $manager->flush('page');

        $this->assertSame(1, $queue->flushAllCount);
    }

    public function testInvalidateTags_ページキャッシュのタグ削除がキューに通知される(): void
    {
        $queue = new SpyPurgeQueue();
        $manager = new CacheManagerDecorator($queue);
        $page = $manager->page();
        assert($page instanceof PageCacheObserver);

        $page->invalidateTags(['bid-1']);

        $this->assertSame([['bid-1']], $queue->enqueuedTags);
    }
}
