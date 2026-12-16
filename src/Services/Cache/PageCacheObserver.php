<?php

namespace Acms\Plugins\CloudflareCache\Services\Cache;

use Acms\Plugins\CloudflareCache\Services\Purge\PurgeQueue;
use Acms\Services\Cache\Adapters\Tag;

/**
 * ページキャッシュアダプタのデコレータ
 *
 * 本体のページキャッシュ削除（invalidateTags / flush）を横取りして PurgeQueue へ
 * 通知する。キャッシュ本体の動作は一切変えない（同じ Symfony アダプタに移譲する）。
 *
 * Hook（cacheClear / saveEntry）ではなくこの層で捕捉するのは、予約公開
 * （main.php の cache_reserve 処理）・エントリー削除・cron の ClearScript など
 * フックが発火しない削除経路を漏れなく拾うため。
 */
class PageCacheObserver extends Tag
{
    private PurgeQueue $queue;

    public function __construct(Tag $inner, PurgeQueue $queue)
    {
        // $adapter は共通の祖先 Standard で protected 宣言されているため、
        // サブクラスであるこのクラスから他インスタンスのものへもアクセスできる
        parent::__construct($inner->adapter);
        $this->queue = $queue;
    }

    /**
     * タグを指定してキャッシュ削除
     *
     * @param mixed $tags 親クラスが型宣言していないため mixed で受けて正規化する
     */
    public function invalidateTags($tags = []): void
    {
        parent::invalidateTags($tags);
        $list = is_array($tags) ? $tags : [$tags];
        $this->queue->enqueueTags(array_values(array_filter($list, 'is_string')));
    }

    /**
     * キャッシュを全削除
     */
    public function flush(): void
    {
        parent::flush();
        $this->queue->enqueueFlushAll();
    }
}
