<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit;

use Acms\Plugins\CloudflareCache\ServiceProvider;
use Acms\TestingFramework\TestCase;

class ServiceProviderTest extends TestCase
{
    /**
     * @var array<string, string|null>
     */
    private array $envBackup = [];

    private const ENV_KEYS = ['CLOUDFLARE_API_TOKEN', 'CLOUDFLARE_ZONE_ID'];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENV_KEYS as $key) {
            $value = $_ENV[$key] ?? null;
            $this->envBackup[$key] = is_string($value) ? $value : null;
            unset($_ENV[$key]);
        }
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

    public function testプラグインの基本情報が定義されている(): void
    {
        $provider = new ServiceProvider();

        $this->assertSame('CloudflareCache', $provider->name);
        $this->assertNotSame('', $provider->version);
        $this->assertSame('cloudflare_cache_index', $provider->menu);
    }

    public function testCheckRequirements_実行環境要件を満たす(): void
    {
        $this->assertTrue((new ServiceProvider())->checkRequirements());
    }

    public function testInit_資格情報未設定なら何もせず正常終了する(): void
    {
        $this->expectNotToPerformAssertions();

        (new ServiceProvider())->init();
    }
}
