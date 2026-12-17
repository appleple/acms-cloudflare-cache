<?php

namespace Acms\Plugins\CloudflareCache\Tests\Doubles;

use Acms\Plugins\CloudflareCache\Services\Purge\PurgeClientInterface;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeResult;

/**
 * 送信内容を記録し、あらかじめ決めた結果を返すクライアント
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

    /**
     * @var array<int, string[]>
     */
    public array $urlCalls = [];

    public ?PurgeResult $tagResult = null;

    public ?PurgeResult $hostResult = null;

    public ?PurgeResult $urlResult = null;

    /**
     * @var array<int, string[]>
     */
    public array $prefixCalls = [];

    public function purgeTags(array $tags): PurgeResult
    {
        $this->tagCalls[] = $tags;
        return $this->tagResult ?? PurgeResult::ok();
    }

    public function purgeHosts(array $hosts): PurgeResult
    {
        $this->hostCalls[] = $hosts;
        return $this->hostResult ?? PurgeResult::ok();
    }

    public function purgePrefixes(array $prefixes): PurgeResult
    {
        $this->prefixCalls[] = $prefixes;
        return PurgeResult::ok();
    }

    public function purgeUrls(array $urls): PurgeResult
    {
        $this->urlCalls[] = $urls;
        return $this->urlResult ?? PurgeResult::ok();
    }
}
