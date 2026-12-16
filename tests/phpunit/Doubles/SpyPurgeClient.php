<?php

namespace Acms\Plugins\CloudflareCache\Tests\Doubles;

use Acms\Plugins\CloudflareCache\Services\Purge\PurgeClientInterface;

/**
 * 送信内容を記録するだけのクライアント
 */
class SpyPurgeClient implements PurgeClientInterface
{
    /**
     * @var array<int, string[]>
     */
    public array $tagCalls = [];

    /**
     * @var array<int, string[]>
     */
    public array $hostCalls = [];

    public function purgeTags(array $tags): bool
    {
        $this->tagCalls[] = $tags;
        return true;
    }

    public function purgeHosts(array $hosts): bool
    {
        $this->hostCalls[] = $hosts;
        return true;
    }
}
