<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit;

use Acms\Plugins\CloudflareCache\Hook;
use Acms\Plugins\CloudflareCache\Services\Config;
use Acms\TestingFramework\TestCase;

class HookTest extends TestCase
{
    private function createHook(string $tagPrefix = ''): Hook
    {
        return new Hook(new Config('token', 'zone', Config::MODE_ALL, [], $tagPrefix));
    }

    public function testBuildTags_本体のページキャッシュと同じタグ体系を返す(): void
    {
        $this->assertSame(['bid-1', 'eid-2'], $this->createHook()->buildTags(1, 2));
    }

    public function testBuildTags_エントリーコンテキストがない場合はブログタグのみ(): void
    {
        $this->assertSame(['bid-1'], $this->createHook()->buildTags(1, null));
    }

    public function testBuildTags_接頭辞を付与する(): void
    {
        $this->assertSame(['site-a-bid-1', 'site-a-eid-2'], $this->createHook('site-a-')->buildTags(1, 2));
    }
}
