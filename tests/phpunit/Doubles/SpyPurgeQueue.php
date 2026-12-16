<?php

namespace Acms\Plugins\CloudflareCache\Tests\Doubles;

use Acms\Plugins\CloudflareCache\Services\Config;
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
        parent::__construct(
            new Config('token', 'zone'),
            new SpyPurgeClient(),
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
