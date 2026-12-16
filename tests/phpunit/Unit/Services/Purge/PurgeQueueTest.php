<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit\Services\Purge;

use Acms\Plugins\CloudflareCache\Services\Config;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeQueue;
use Acms\Plugins\CloudflareCache\Tests\Doubles\SpyPurgeClient;
use Acms\TestingFramework\TestCase;

class PurgeQueueTest extends TestCase
{
    /**
     * @var array<int, callable>
     */
    private array $registered = [];

    /**
     * @param string[] $hosts
     */
    private function createQueue(
        SpyPurgeClient $client,
        string $tagPrefix = '',
        array $hosts = ['www.example.com'],
        string $mode = Config::MODE_ALL
    ): PurgeQueue {
        return new PurgeQueue(
            new Config('token', 'zone', $mode, $hosts, $tagPrefix),
            $client,
            function (callable $callback): void {
                $this->registered[] = $callback;
            }
        );
    }

    public function testSend_タグを重複除去し接頭辞を付けて1回で送る(): void
    {
        $client = new SpyPurgeClient();
        $queue = $this->createQueue($client, 'site-a-');

        $queue->enqueueTags(['bid-1', 'eid-2']);
        $queue->enqueueTags(['eid-2']);
        $queue->send();

        $this->assertCount(1, $this->registered, 'シャットダウン登録は 1 回だけ');
        $this->assertSame([['site-a-bid-1', 'site-a-eid-2']], $client->tagCalls);
        $this->assertSame([], $client->hostCalls);
    }

    public function testSend_全削除はホスト名パージになる(): void
    {
        $client = new SpyPurgeClient();
        $queue = $this->createQueue($client);

        $queue->enqueueTags(['bid-1']);
        $queue->enqueueFlushAll();
        $queue->send();

        $this->assertSame([['www.example.com']], $client->hostCalls);
        $this->assertSame([], $client->tagCalls);
    }

    public function testSend_100件を超えるタグはホスト名パージにまとめる(): void
    {
        $client = new SpyPurgeClient();
        $queue = $this->createQueue($client);

        $queue->enqueueTags(array_map(static fn (int $i): string => 'eid-' . $i, range(1, 101)));
        $queue->send();

        $this->assertSame([['www.example.com']], $client->hostCalls);
        $this->assertSame([], $client->tagCalls);
    }

    public function testSend_ちょうど100件ならタグで送る(): void
    {
        $client = new SpyPurgeClient();
        $queue = $this->createQueue($client);

        $queue->enqueueTags(array_map(static fn (int $i): string => 'eid-' . $i, range(1, 100)));
        $queue->send();

        $this->assertCount(1, $client->tagCalls);
        $this->assertCount(100, $client->tagCalls[0]);
    }

    public function testSend_ホスト名が未設定なら全削除は送らない(): void
    {
        $client = new SpyPurgeClient();
        $queue = $this->createQueue($client, '', []);

        $queue->enqueueFlushAll();
        $queue->send();

        $this->assertSame([], $client->hostCalls);
    }

    public function testSend_イベントがなければ何も送らない(): void
    {
        $client = new SpyPurgeClient();
        $this->createQueue($client)->send();

        $this->assertSame([], $client->tagCalls);
        $this->assertSame([], $client->hostCalls);
    }

    public function testSend_エントリーのみでは全削除とbidを伝えずeidだけ送る(): void
    {
        $client = new SpyPurgeClient();
        $queue = $this->createQueue($client, 'site-a-', ['www.example.com'], Config::MODE_ENTRY);

        $queue->enqueueTags(['eid-2']);
        $queue->enqueueTags(['bid-1']);
        $queue->enqueueFlushAll();
        $queue->send();

        $this->assertSame([['site-a-eid-2']], $client->tagCalls);
        $this->assertSame([], $client->hostCalls);
    }

    public function testSend_エントリーのみでeidがなければ何も送らない(): void
    {
        $client = new SpyPurgeClient();
        $queue = $this->createQueue($client, '', ['www.example.com'], Config::MODE_ENTRY);

        $queue->enqueueTags(['bid-1']);
        $queue->enqueueFlushAll();
        $queue->send();

        $this->assertSame([], $client->tagCalls);
        $this->assertSame([], $client->hostCalls);
    }
}
