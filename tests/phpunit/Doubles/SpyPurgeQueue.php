<?php

namespace Acms\Plugins\CloudflareCache\Tests\Doubles;

use Acms\Plugins\CloudflareCache\Services\Config;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeGateway;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeQueue;

/**
 * enqueue 呼び出しを記録するだけの PurgeQueue（キャッシュデコレータのテスト用）
 */
class SpyPurgeQueue extends PurgeQueue
{
    /**
     * @var array<int, string[]>
     */
    public array $enqueuedTags = [];

    public int $flushAllCount = 0;

    public function __construct()
    {
        $config = new Config('token', 'zone');
        parent::__construct(
            $config,
            new PurgeGateway($config, static fn (string $zoneId): SpyPurgeClient => new SpyPurgeClient()),
            null,
            static fn (string $tag): ?string => null,
            static fn (): array => [],
            static fn (int $entryId): string => '',
            static function (): void {
                // シャットダウン登録は無効化
            }
        );
    }

    public function enqueueTags(array $tags): void
    {
        $this->enqueuedTags[] = $tags;
    }

    public function enqueueFlushAll(): void
    {
        $this->flushAllCount++;
    }
}
