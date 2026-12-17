<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit\Services;

use Acms\Plugins\CloudflareCache\Services\Config;
use Acms\TestingFramework\TestCase;

class ConfigTest extends TestCase
{
    public function testParseHosts_改行とカンマで区切り重複と空要素を除く(): void
    {
        $this->assertSame(
            ['www.example.com', 'example.com'],
            Config::parseHosts("www.example.com\n\nExample.com, www.example.com,")
        );
    }

    public function testIsCredentialed_TokenとZoneIDが揃っているときだけtrue(): void
    {
        $this->assertTrue((new Config('token', 'zone'))->isCredentialed());
        $this->assertFalse((new Config('', 'zone'))->isCredentialed());
        $this->assertFalse((new Config('token', ''))->isCredentialed());
    }

    public function testNormalizeMode_不明な値はentryとして扱う(): void
    {
        $this->assertSame(Config::MODE_ENTRY, Config::normalizeMode('entry'));
        $this->assertSame(Config::MODE_OFF, Config::normalizeMode('off'));
        $this->assertSame(Config::MODE_ALL, Config::normalizeMode('all'));
        $this->assertSame(Config::MODE_ENTRY, Config::normalizeMode(''));
        $this->assertSame(Config::MODE_ENTRY, Config::normalizeMode('on'));
    }

    public function testモードごとの判定(): void
    {
        $this->assertFalse((new Config('t', 'z', Config::MODE_OFF))->isAutoPurge());
        $this->assertTrue((new Config('t', 'z', Config::MODE_ENTRY))->isAutoPurge());
        $this->assertTrue((new Config('t', 'z', Config::MODE_ENTRY))->isEntryOnly());
        $this->assertFalse((new Config('t', 'z', Config::MODE_ALL))->isEntryOnly());
    }

    public function testZoneIdForHost_1つならすべてそのゾーン(): void
    {
        $config = new Config('t', 'zone-x');

        $this->assertSame('zone-x', $config->zoneIdForHost('www.example.org'));
    }

    public function testZoneIdForHost_ドメインとの対応から最長一致で決める(): void
    {
        $config = new Config('t', 'example.com=zone-a, sub.example.com=zone-s ,example.org=zone-b');

        $this->assertSame('zone-a', $config->zoneIdForHost('www.example.com'));
        $this->assertSame('zone-a', $config->zoneIdForHost('example.com'));
        $this->assertSame('zone-s', $config->zoneIdForHost('a.sub.example.com'));
        $this->assertSame('zone-b', $config->zoneIdForHost('WWW.EXAMPLE.ORG'));
        $this->assertNull($config->zoneIdForHost('notexample.com'), '末尾が一致してもドメインの区切りでなければ対象外');
        $this->assertNull($config->zoneIdForHost('www.example.net'));
        $this->assertTrue($config->isCredentialed());
    }

    public function testCreateFromEnvironment_設定値を読む関数から組み立てる(): void
    {
        $values = [
            Config::CONFIG_PURGE_MODE => 'all',
            Config::CONFIG_EXTRA_HOSTS => "example.com
www.example.com",
            Config::CONFIG_ENTRY_TTL => '86400',
            Config::CONFIG_HEADER_CONTROL => 'off',
        ];
        $config = Config::createFromEnvironment(static fn (string $key, string $default): string => $values[$key] ?? $default);

        $this->assertSame(Config::MODE_ALL, $config->purgeMode());
        $this->assertSame(['example.com', 'www.example.com'], $config->extraHosts());
        $this->assertSame(86400, $config->entryTtl());
        $this->assertNull($config->defaultTtl());
        $this->assertFalse($config->isHeaderControl());
    }
}
