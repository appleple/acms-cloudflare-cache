<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit\Services\Purge;

use Acms\Plugins\CloudflareCache\Services\Config;
use Acms\Plugins\CloudflareCache\Services\Purge\FailureNotice;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeGateway;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeQueue;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeResult;
use Acms\Plugins\CloudflareCache\Tests\Doubles\SpyPurgeClient;
use Acms\TestingFramework\TestCase;

class PurgeQueueTest extends TestCase
{
    /**
     * @var array<int, callable>
     */
    private array $registered = [];

    /**
     * @var array<string, SpyPurgeClient> Zone ID => クライアント
     */
    private array $clients = [];

    private FailureNotice $notice;

    private string $noticePath = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->noticePath = sys_get_temp_dir() . '/cf-cache-notice-' . uniqid() . '.json';
        $this->notice = new FailureNotice($this->noticePath);
    }

    protected function tearDown(): void
    {
        @unlink($this->noticePath);
        parent::tearDown();
    }

    private function client(string $zoneId = 'zone-a'): SpyPurgeClient
    {
        return $this->clients[$zoneId] ??= new SpyPurgeClient();
    }

    /**
     * ブログ 1: www.example.com（zone-a）、ブログ 2: www.example.org（zone-b）
     * エントリー 2・3 はブログ 1、エントリー 9 はブログ 2
     */
    private function createQueue(string $mode = Config::MODE_ALL, string $tagPrefix = ''): PurgeQueue
    {
        $config = new Config('token', 'example.com=zone-a,example.org=zone-b', $mode, [], $tagPrefix);
        $hosts = [1 => 'www.example.com', 2 => 'www.example.org'];
        $entryBlog = [2 => 1, 3 => 1, 9 => 2];
        return new PurgeQueue(
            $config,
            new PurgeGateway($config, fn (string $zoneId): SpyPurgeClient => $this->client($zoneId)),
            $this->notice,
            static function (string $tag) use ($hosts, $entryBlog): ?string {
                if (preg_match('/^(bid|eid)-(\d+)$/', $tag, $m) !== 1) {
                    return null;
                }
                $blogId = $m[1] === 'eid' ? ($entryBlog[(int) $m[2]] ?? 0) : (int) $m[2];
                return $hosts[$blogId] ?? null;
            },
            static fn (): array => array_values($hosts),
            static fn (int $entryId): string => $entryId === 404 ? '' : 'https://www.example.com/entry-' . $entryId . '.html',
            function (callable $callback): void {
                $this->registered[] = $callback;
            }
        );
    }

    public function testSend_タグを重複除去し接頭辞を付けて1回で送る(): void
    {
        $queue = $this->createQueue(Config::MODE_ALL, 'site-a-');

        $queue->enqueueTags(['bid-1', 'eid-2']);
        $queue->enqueueTags(['eid-2']);
        $queue->send();

        $this->assertCount(1, $this->registered, 'シャットダウン登録は 1 回だけ');
        $this->assertSame([['site-a-bid-1', 'site-a-eid-2']], $this->client('zone-a')->tagCalls);
    }

    public function testSend_タグはブログのホスト名のゾーンに分けて送る(): void
    {
        $queue = $this->createQueue();

        $queue->enqueueTags(['eid-2', 'eid-9']);
        $queue->send();

        $this->assertSame([['eid-2']], $this->client('zone-a')->tagCalls);
        $this->assertSame([['eid-9']], $this->client('zone-b')->tagCalls);
    }

    public function testSend_全削除はサイト全体のホスト名をゾーンごとに送る(): void
    {
        $queue = $this->createQueue();

        $queue->enqueueTags(['bid-1']);
        $queue->enqueueFlushAll();
        $queue->send();

        $this->assertSame([['www.example.com']], $this->client('zone-a')->hostCalls);
        $this->assertSame([['www.example.org']], $this->client('zone-b')->hostCalls);
        $this->assertSame([], $this->client('zone-a')->tagCalls);
    }

    public function testSend_100件を超えるタグはサイト全体のホスト名パージにまとめる(): void
    {
        $queue = $this->createQueue();

        $queue->enqueueTags(array_map(static fn (int $i): string => 'eid-' . $i, range(1, 101)));
        $queue->send();

        $this->assertSame([['www.example.com']], $this->client('zone-a')->hostCalls);
        $this->assertSame([], $this->client('zone-a')->tagCalls);
    }

    public function testSend_エントリーのみでは全削除とbidを伝えずeidだけ送る(): void
    {
        $queue = $this->createQueue(Config::MODE_ENTRY);

        $queue->enqueueTags(['eid-2', 'bid-1']);
        $queue->enqueueFlushAll();
        $queue->send();

        $this->assertSame([['eid-2']], $this->client('zone-a')->tagCalls);
        $this->assertSame([], $this->client('zone-a')->hostCalls);
    }

    public function testSend_エントリーのみでeidがなければ何も送らない(): void
    {
        $queue = $this->createQueue(Config::MODE_ENTRY);

        $queue->enqueueTags(['bid-1']);
        $queue->enqueueFlushAll();
        $queue->send();

        $this->assertSame([], $this->clients);
    }

    public function testSend_タグが429ならエントリーのURLパージに切り替える(): void
    {
        $this->client('zone-a')->tagResult = PurgeResult::failure(429, 'rate limited');
        $queue = $this->createQueue();

        $queue->enqueueTags(['eid-2', 'eid-3']);
        $queue->send();

        $this->assertSame([['https://www.example.com/entry-2.html', 'https://www.example.com/entry-3.html']], $this->client('zone-a')->urlCalls);
        $this->assertNull($this->notice->read(), '代替が成功したら未反映の記録は残さない');
    }

    public function testSend_URLパージも失敗したら未反映として記録する(): void
    {
        $this->client('zone-a')->tagResult = PurgeResult::failure(429, 'rate limited');
        $this->client('zone-a')->urlResult = PurgeResult::failure(500, 'server error');
        $queue = $this->createQueue();

        $queue->enqueueTags(['eid-2']);
        $queue->send();

        $this->assertSame('tags', $this->notice->read()['kind'] ?? null);
        $this->assertSame(500, $this->notice->read()['status'] ?? null);
    }

    public function testSend_429以外の失敗はURLパージせず記録する(): void
    {
        $this->client('zone-a')->tagResult = PurgeResult::failure(403, 'auth');
        $queue = $this->createQueue();

        $queue->enqueueTags(['eid-2']);
        $queue->send();

        $this->assertSame([], $this->client('zone-a')->urlCalls);
        $this->assertSame(403, $this->notice->read()['status'] ?? null);
    }

    public function testSend_URLを求められなければ記録する(): void
    {
        $this->client('zone-a')->tagResult = PurgeResult::failure(429, 'rate limited');
        $queue = $this->createQueue();

        $queue->enqueueTags(['eid-404', 'eid-2']);
        $queue->send();

        $this->assertSame([['https://www.example.com/entry-2.html']], $this->client('zone-a')->urlCalls);
    }

    public function testSend_ホスト名パージの失敗も記録する(): void
    {
        $this->client('zone-a')->hostResult = PurgeResult::failure(429, 'rate limited');
        $queue = $this->createQueue();

        $queue->enqueueFlushAll();
        $queue->send();

        $this->assertSame('hosts', $this->notice->read()['kind'] ?? null);
    }

    public function testSend_イベントがなければ何も送らない(): void
    {
        $this->createQueue()->send();

        $this->assertSame([], $this->clients);
    }
}
