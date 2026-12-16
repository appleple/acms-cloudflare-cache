<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit\Services\Cache;

use Acms\Plugins\CloudflareCache\Services\Cache\PageCacheObserver;
use Acms\Plugins\CloudflareCache\Tests\Doubles\SpyPurgeQueue;
use Acms\Services\Cache\Adapters\Tag;
use Acms\TestingFramework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

class PageCacheObserverTest extends TestCase
{
    private function createObserver(SpyPurgeQueue $queue): PageCacheObserver
    {
        $inner = new Tag(new TagAwareAdapter(new ArrayAdapter()));
        return new PageCacheObserver($inner, $queue);
    }

    public function testInvalidateTags_キャッシュ削除とキュー通知の両方を行う(): void
    {
        $queue = new SpyPurgeQueue();
        $observer = $this->createObserver($queue);
        $observer->put('key1', 'value1', 0, ['bid-1', 'eid-2']);

        $observer->invalidateTags(['eid-2']);

        $this->assertFalse($observer->has('key1'), 'キャッシュ本体からも削除されること');
        $this->assertSame([['eid-2']], $queue->enqueuedTags);
    }

    public function testFlush_キャッシュ全削除とキュー通知の両方を行う(): void
    {
        $queue = new SpyPurgeQueue();
        $observer = $this->createObserver($queue);
        $observer->put('key1', 'value1', 0, ['bid-1']);

        $observer->flush();

        $this->assertFalse($observer->has('key1'), 'キャッシュ本体からも削除されること');
        $this->assertSame(1, $queue->flushAllCount);
    }

    public function testデコレートしてもキャッシュの読み書きは通常どおり動作する(): void
    {
        $queue = new SpyPurgeQueue();
        $observer = $this->createObserver($queue);

        $observer->put('key1', 'value1', 0, ['bid-1']);

        $this->assertTrue($observer->has('key1'));
        $this->assertSame('value1', $observer->get('key1'));
        $this->assertSame([], $queue->enqueuedTags, '書き込みではキューに通知しないこと');
    }
}
