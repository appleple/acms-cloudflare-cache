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
}
