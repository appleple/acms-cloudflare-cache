<?php

namespace Acms\Plugins\CloudflareCache\Tests\Unit\Services\Site;

use Acms\Plugins\CloudflareCache\Services\Site\SiteMap;
use Acms\TestingFramework\TestCase;

class SiteMapTest extends TestCase
{
    private function createSiteMap(): SiteMap
    {
        return new SiteMap([
            1 => ['name' => 'ルート', 'url' => 'https://www.example.com/'],
            2 => ['name' => 'ブログ A', 'url' => 'https://www.example.com/blog-a/'],
            3 => ['name' => 'ブログ A の子', 'url' => 'https://www.example.com/blog-a/child/'],
            4 => ['name' => '別ドメイン', 'url' => 'https://www.example.org/'],
        ], ['example.com']);
    }

    public function testSiteHosts_全ブログのホスト名と追加のホスト名を重複なしで返す(): void
    {
        $this->assertSame(['www.example.com', 'www.example.org', 'example.com'], $this->createSiteMap()->siteHosts());
    }

    public function testBlogTarget_トップがドメイン直下ならホスト名、サブディレクトリならプレフィックス(): void
    {
        $siteMap = $this->createSiteMap();

        $this->assertSame(['type' => 'host', 'value' => 'www.example.com'], $siteMap->blogTarget(1));
        $this->assertSame(['type' => 'prefix', 'value' => 'www.example.com/blog-a'], $siteMap->blogTarget(2));
        $this->assertSame(['type' => 'host', 'value' => 'www.example.org'], $siteMap->blogTarget(4));
        $this->assertNull($siteMap->blogTarget(99));
    }

    public function testHostOfBlog(): void
    {
        $this->assertSame('www.example.org', $this->createSiteMap()->hostOfBlog(4));
        $this->assertNull($this->createSiteMap()->hostOfBlog(99));
    }
}
