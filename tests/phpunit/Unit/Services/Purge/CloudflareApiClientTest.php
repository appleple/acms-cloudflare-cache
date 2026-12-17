<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit\Services\Purge;

use Acms\Plugins\CloudflareCache\Services\Purge\CloudflareApiClient;
use Acms\TestingFramework\TestCase;

class CloudflareApiClientTest extends TestCase
{
    /**
     * @var array<int, array{url: string, headers: array<int, string>, body: string}>
     */
    private array $requests = [];

    private function createClient(int $status, string $response): CloudflareApiClient
    {
        return new CloudflareApiClient('secret-token', 'zone123', function (string $url, array $headers, string $body) use ($status, $response): array {
            $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $body];
            return [$status, $response];
        });
    }

    public function testPurgeTags_ゾーンのpurge_cacheへBearerでタグを送る(): void
    {
        $result = $this->createClient(200, '{"success":true,"errors":[],"result":{"id":"x"}}')->purgeTags(['eid-2', 'eid-2', 'bid-1']);

        $this->assertTrue($result->success);
        $this->assertCount(1, $this->requests);
        $this->assertSame('https://api.cloudflare.com/client/v4/zones/zone123/purge_cache', $this->requests[0]['url']);
        $this->assertContains('Authorization: Bearer secret-token', $this->requests[0]['headers']);
        $this->assertSame('{"tags":["eid-2","bid-1"]}', $this->requests[0]['body'], '重複は除く');
    }

    public function testPurgeHostsとPurgeUrlsの本文(): void
    {
        $client = $this->createClient(200, '{"success":true}');

        $client->purgeHosts(['www.example.com']);
        $client->purgeUrls(['https://www.example.com/a/entry-1.html']);

        $this->assertSame('{"hosts":["www.example.com"]}', $this->requests[0]['body']);
        $this->assertSame('{"files":["https://www.example.com/a/entry-1.html"]}', $this->requests[1]['body']);
    }

    public function test429は回数制限として失敗を返す(): void
    {
        $result = $this->createClient(429, '{"success":false,"errors":[{"code":10000,"message":"rate limited"}]}')->purgeTags(['eid-2']);

        $this->assertFalse($result->success);
        $this->assertTrue($result->isRateLimited());
        $this->assertSame('10000 rate limited', $result->message);
    }

    public function test応答がJSONでない失敗も扱える(): void
    {
        $result = $this->createClient(502, '<html>bad gateway</html>')->purgeHosts(['www.example.com']);

        $this->assertFalse($result->success);
        $this->assertSame('HTTP 502', $result->message);
    }

    public function test通信の例外は失敗として返し外へ投げない(): void
    {
        $client = new CloudflareApiClient('t', 'z', static function (): array {
            throw new \RuntimeException('timeout');
        });

        $result = $client->purgeTags(['eid-1']);

        $this->assertFalse($result->success);
        $this->assertSame('timeout', $result->message);
    }

    public function test空なら送らず100件を超えると送らずに失敗する(): void
    {
        $client = $this->createClient(200, '{"success":true}');

        $this->assertTrue($client->purgeTags([])->success);
        $this->assertFalse($client->purgeUrls(array_map(static fn (int $i): string => 'https://e.com/' . $i, range(1, 101)))->success);
        $this->assertSame([], $this->requests);
    }
}
