<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit\Services\Purge;

use Acms\Plugins\CloudflareCache\Services\Config;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeGateway;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeResult;
use Acms\Plugins\CloudflareCache\Tests\Doubles\SpyPurgeClient;
use Acms\TestingFramework\TestCase;

class PurgeGatewayTest extends TestCase
{
    /**
     * @var array<string, SpyPurgeClient>
     */
    private array $clients = [];

    private function client(string $zoneId): SpyPurgeClient
    {
        return $this->clients[$zoneId] ??= new SpyPurgeClient();
    }

    private function createGateway(string $zoneSetting = 'example.com=zone-a,example.org=zone-b'): PurgeGateway
    {
        return new PurgeGateway(new Config('token', $zoneSetting), fn (string $zoneId): SpyPurgeClient => $this->client($zoneId));
    }

    public function testホスト名とURLとプレフィックスをゾーンごとに分けて送る(): void
    {
        $gateway = $this->createGateway();

        $gateway->purgeHosts(['www.example.com', 'www.example.org', 'example.com']);
        $gateway->purgeUrls(['https://www.example.org/a.html', 'https://www.example.com/b.html']);
        $gateway->purgePrefixes(['www.example.com/blog-a']);

        $this->assertSame([['www.example.com', 'example.com']], $this->client('zone-a')->hostCalls);
        $this->assertSame([['www.example.org']], $this->client('zone-b')->hostCalls);
        $this->assertSame([['https://www.example.com/b.html']], $this->client('zone-a')->urlCalls);
        $this->assertSame([['https://www.example.org/a.html']], $this->client('zone-b')->urlCalls);
        $this->assertSame([['www.example.com/blog-a']], $this->client('zone-a')->prefixCalls);
    }

    public function testゾーンが1つならすべてそこへ送る(): void
    {
        $this->createGateway('zone-x')->purgeHosts(['www.example.com', 'www.example.org']);

        $this->assertSame([['www.example.com', 'www.example.org']], $this->client('zone-x')->hostCalls);
    }

    public function testどのゾーンにも当てはまらないものは送らず全部外れたら失敗(): void
    {
        $gateway = $this->createGateway();

        $partial = $gateway->purgeHosts(['www.example.com', 'www.example.net']);
        $none = $gateway->purgeHosts(['www.example.net']);

        $this->assertTrue($partial->success);
        $this->assertSame([['www.example.com']], $this->client('zone-a')->hostCalls);
        $this->assertFalse($none->success);
    }

    public function test100件を超えると分けて送る(): void
    {
        $this->createGateway('zone-x')->purgeUrls(array_map(static fn (int $i): string => 'https://www.example.com/' . $i, range(1, 150)));

        $this->assertCount(2, $this->client('zone-x')->urlCalls);
        $this->assertCount(100, $this->client('zone-x')->urlCalls[0]);
    }

    public function test失敗が混じれば失敗を返し429を優先する(): void
    {
        $this->client('zone-a')->hostResult = PurgeResult::failure(500, 'x');
        $this->client('zone-b')->hostResult = PurgeResult::failure(429, 'y');

        $result = $this->createGateway()->purgeHosts(['www.example.com', 'www.example.org']);

        $this->assertTrue($result->isRateLimited());
    }

    public function testタグはホスト名のゾーンにまとめる(): void
    {
        $this->createGateway()->purgeTags(['www.example.com' => ['eid-1'], 'example.com' => ['eid-2'], 'www.example.org' => ['eid-3']]);

        $this->assertSame([['eid-1', 'eid-2']], $this->client('zone-a')->tagCalls);
        $this->assertSame([['eid-3']], $this->client('zone-b')->tagCalls);
    }
}
