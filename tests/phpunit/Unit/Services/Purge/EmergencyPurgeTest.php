<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit\Services\Purge;

use Acms\Plugins\CloudflareCache\Services\Config;
use Acms\Plugins\CloudflareCache\Services\Purge\EmergencyPurge;
use Acms\Plugins\CloudflareCache\Services\Purge\FailureNotice;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeGateway;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeResult;
use Acms\Plugins\CloudflareCache\Services\Site\SiteMap;
use Acms\Plugins\CloudflareCache\Tests\Doubles\SpyPurgeClient;
use Acms\TestingFramework\TestCase;

class EmergencyPurgeTest extends TestCase
{
    private string $noticePath = '';

    private SpyPurgeClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->noticePath = sys_get_temp_dir() . '/cf-cache-emergency-' . uniqid() . '.json';
        $this->client = new SpyPurgeClient();
    }

    protected function tearDown(): void
    {
        @unlink($this->noticePath);
        parent::tearDown();
    }

    private function create(bool $credentialed = true): EmergencyPurge
    {
        $config = new Config($credentialed ? 't' : '', $credentialed ? 'zone' : '');
        return new EmergencyPurge(
            $config,
            new PurgeGateway($config, fn (string $zoneId): SpyPurgeClient => $this->client),
            new SiteMap([
                1 => ['name' => 'ルート', 'url' => 'https://www.example.com/'],
                2 => ['name' => 'ブログ A', 'url' => 'https://www.example.com/blog-a/'],
                3 => ['name' => '別ドメイン', 'url' => 'https://www.example.org/'],
            ], ['example.com']),
            new FailureNotice($this->noticePath)
        );
    }

    public function testサイト全体はルートブログの画面からだけ全ホスト名を消せる(): void
    {
        $notice = new FailureNotice($this->noticePath);
        $notice->record('tags', ['eid-1'], PurgeResult::failure(429, 'x'));

        $child = $this->create()->run(EmergencyPurge::TARGET_SITE, false, 2);
        $root = $this->create()->run(EmergencyPurge::TARGET_SITE, true, 1);

        $this->assertFalse($child['success']);
        $this->assertTrue($root['success']);
        $this->assertSame([['www.example.com', 'www.example.org', 'example.com']], $this->client->hostCalls);
        $this->assertNull($notice->read(), 'サイト全体を消したら未反映の記録を消す');
    }

    public function testこのブログはサブディレクトリならプレフィックスで消す(): void
    {
        $result = $this->create()->run(EmergencyPurge::TARGET_BLOG, false, 2);

        $this->assertTrue($result['success']);
        $this->assertSame([['www.example.com/blog-a']], $this->client->prefixCalls);
        $this->assertSame([], $this->client->hostCalls);
    }

    public function testこのブログはドメイン直下ならホスト名で消す(): void
    {
        $this->create()->run(EmergencyPurge::TARGET_BLOG, true, 3);

        $this->assertSame([['www.example.org']], $this->client->hostCalls);
        $this->assertSame([], $this->client->prefixCalls);
    }

    public function test不明な対象は実行しない(): void
    {
        $this->assertFalse($this->create()->run('urls', true, 1)['success']);
        $this->assertSame([], $this->client->hostCalls);
    }

    public function test資格情報がなければ実行しない(): void
    {
        $this->assertFalse($this->create(false)->run(EmergencyPurge::TARGET_SITE, true, 1)['success']);
        $this->assertSame([], $this->client->hostCalls);
    }

    public function test失敗したら理由を返し未反映の記録は消さない(): void
    {
        $notice = new FailureNotice($this->noticePath);
        $notice->record('tags', ['eid-1'], PurgeResult::failure(429, 'x'));
        $this->client->hostResult = PurgeResult::failure(429, 'rate limited');

        $result = $this->create()->run(EmergencyPurge::TARGET_SITE, true, 1);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('回数制限', $result['message']);
        $this->assertNotNull($notice->read());
    }
}
