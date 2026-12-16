<?php

namespace Acms\Plugins\CloudflareCache\Services\Cache;

use Acms\Plugins\CloudflareCache\Services\Purge\PurgeQueue;
use Acms\Services\Cache\Adapters\Tag;
use Acms\Services\Cache\CacheManager;
use Acms\Services\Cache\CacheTypeRegistry;

/**
 * ページキャッシュの削除を PurgeQueue へ通知する CacheManager
 *
 * ServiceProvider::init() でコンテナの 'cache' サービスと差し替えられる。
 * ページキャッシュ以外（template / config / field / temp / module など）は親クラスの実装をそのまま使う。
 *
 * 削除の捕捉は 2 か所で行う。
 * - page(): 返すアダプタを PageCacheObserver で包み、invalidateTags() / flush() を捕捉する
 * - flush($type): 本体 3.2.42 以降の flush('page') / allFlush() は page() を経由せず
 *   内部の store('page') を直接使うため、ここでも全削除を捕捉する
 *   （3.2.41 以前は page() 経由なので二重に通知されるが、PurgeQueue 側でまとめられる）
 */
class CacheManagerDecorator extends CacheManager
{
    private PurgeQueue $queue;

    private ?PageCacheObserver $decoratedPage = null;

    /**
     * @param CacheTypeRegistry|null $registry 本体のキャッシュ種別レジストリ（3.2.42 以降）。
     *   null で作ると本体の種別だけで作り直され、他の拡張アプリが登録した種別が失われるため、
     *   コンテナの 'cache.types' を渡す。3.2.41 以前の本体には存在しないため null のまま使う
     */
    public function __construct(PurgeQueue $queue, ?CacheTypeRegistry $registry = null)
    {
        if ($registry !== null) {
            parent::__construct($registry);
        } else {
            parent::__construct();
        }
        $this->queue = $queue;
    }

    /**
     * ページ用キャッシュ
     *
     * 本体 3.2.42 以降は戻り値を Tag と宣言しているが、それ以前は AdapterInterface と宣言しているため、
     * 想定外のアダプタが返る古い構成に備えて instanceof の確認を残している。
     *
     * @return \Acms\Services\Cache\Adapters\Tag
     */
    public function page()
    {
        if ($this->decoratedPage === null) {
            $page = parent::page();
            if (!$page instanceof Tag) {
                // 想定外のアダプタ構成ではデコレートせず素通しする（安全側）
                return $page;
            }
            $this->decoratedPage = new PageCacheObserver($page, $this->queue);
        }
        return $this->decoratedPage;
    }

    /**
     * 種類を指定したキャッシュの全クリア
     *
     * 親クラスが戻り値の型を宣言していないため、ここでも宣言しない（宣言すると古い本体と非互換になりうる）
     *
     * @param string $type 種類の名前
     * @return void
     */
    public function flush($type)
    {
        parent::flush($type);
        if ($type === 'page') {
            $this->queue->enqueueFlushAll();
        }
    }
}
