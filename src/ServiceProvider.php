<?php

namespace Acms\Plugins\CloudflareCache;

use ACMS_App;
use Acms\Plugins\CloudflareCache\Services\Cache\CacheManagerDecorator;
use Acms\Plugins\CloudflareCache\Services\Header\CacheHeaderRewriter;
use Acms\Plugins\CloudflareCache\Services\Plugin;
use Acms\Plugins\CloudflareCache\Services\Purge\FailureNotice;
use Acms\Services\Cache\CacheTypeRegistry;
use Acms\Services\Common\InjectTemplate;
use Acms\Services\Container;
use Acms\Services\Facades\Cache;
use Acms\Services\Facades\Facade;
use Acms\Services\Facades\Twig;

class ServiceProvider extends ACMS_App
{
    /**
     * @var string
     */
    public $version = '0.2.0';

    /**
     * 対応している本体の最低の版
     */
    public const MIN_CORE_VERSION = '3.2.41';

    /**
     * @var string
     */
    public $name = 'CloudflareCache';

    /**
     * @var string
     */
    public $author = 'com.appleple';

    /**
     * @var bool
     */
    public $module = false;

    /**
     * @var false|string
     */
    public $menu = 'cloudflare_cache_index';

    /**
     * 同じリクエストで実行した緊急パージの結果（設定画面に表示する）
     *
     * @var array{success: bool, message: string}|null
     */
    public static ?array $lastPurge = null;

    /**
     * @var string
     */
    public $desc = 'Cloudflare 向けのキャッシュヘッダー（エントリー詳細とそれ以外で CDN の TTL を分ける）と、キャッシュの削除（自動・緊急）を扱います。';

    /**
     * サービスの初期処理（リクエストのたびに呼ばれるため登録だけを行う）
     *
     * @return void
     */
    public function init()
    {
        $this->registerAdminPage();

        $config = Plugin::config();

        // キャッシュヘッダーの書き換えと Cache-Tag の付与（資格情報がなくてもヘッダー制御は動く）
        $container = $this->container();
        if ($container !== null && self::isSupportedCore()) {
            (new CacheHeaderRewriter($config))->register($container);
        }

        if (!$config->isCredentialed() || !$config->isAutoPurge()) {
            // .env に API Token / Zone ID が未設定、または自動パージがオフのときは削除の捕捉をしない
            return;
        }

        $queue = Plugin::queue($config);

        // ページキャッシュ削除の全経路（管理画面のキャッシュクリア・POST 後の自動クリア・
        // 予約公開/掲載終了・cron の ClearScript）を漏れなく捕捉するため、Hook ではなく
        // 'cache' サービス自体をデコレータへ差し替える
        if (!$this->swapCacheService(new CacheManagerDecorator($queue, $this->cacheTypeRegistry()))) {
            if (class_exists('AcmsLogger')) {
                \AcmsLogger::warning('Cloudflare Cache: cache サービスの差し替えに失敗したため、自動パージを無効化しました');
            }
        }
    }

    /**
     * 管理画面の設定ページ（Twig）を登録する
     */
    private function registerAdminPage(): void
    {
        if (!defined('ADMIN') || ADMIN !== 'app_' . $this->menu) {
            return;
        }
        Twig::addTemplatePath(PLUGIN_LIB_DIR . 'CloudflareCache/template', 'cloudflare-cache');
        $inject = InjectTemplate::singleton();
        // 描画は POST モジュール（緊急パージ）の実行後に行われるため、その結果をここで渡せる
        $inject->add('admin-main', static function (): string {
            // 同じリクエストで設定を保存した直後でも新しい値を表示するため、読み直す
            Plugin::reset();
            $config = Plugin::config();
            $siteMap = Plugin::siteMap();
            $isRootBlog = BID === RBID;
            return Twig::renderTemplate('@cloudflare-cache/admin/main.twig', [
                'cf_is_root_blog' => $isRootBlog,
                'cf_credentialed' => $config->isCredentialed(),
                'cf_dry_run' => $config->isDryRun(),
                'cf_site_hosts' => $siteMap->siteHosts(),
                'cf_blog_scope' => $siteMap->blogTarget(BID),
                // 本体のクライアントキャッシュ（cache_expire_client）が 0 のブログでは、本体が no-store を返すため何も書き換わらない
                'cf_client_cache' => intval(config('cache_expire_client')),
                'cf_failure' => $isRootBlog ? FailureNotice::createDefault()->read() : null,
                'cf_purge' => self::$lastPurge,
            ]);
        });
        $inject->add('admin-topicpath', PLUGIN_DIR . 'CloudflareCache/template/admin/topicpath.html');
    }

    /**
     * 本体の DI コンテナ（Facade が保持しているもの）
     */
    private function container(): ?Container
    {
        $container = (new \ReflectionProperty(Facade::class, 'container'))->getValue();
        return $container instanceof Container ? $container : null;
    }

    /**
     * 本体のキャッシュ種別レジストリ（3.2.42 以降の 'cache.types'）。それ以前の本体では null
     */
    private function cacheTypeRegistry(): ?CacheTypeRegistry
    {
        $container = $this->container();
        if ($container === null || !$container->exists('cache.types')) {
            return null;
        }
        $registry = $container->make('cache.types');
        return $registry instanceof CacheTypeRegistry ? $registry : null;
    }

    /**
     * コンテナの 'cache' サービスをデコレータへ差し替える
     *
     * bind + Closure での再登録にしているのは、singleton 登録だと解決済みインスタンスの
     * キャッシュが残っていた場合に差し替えが反映されないため（Akamai Fast Purge と同じ手順）。
     */
    private function swapCacheService(CacheManagerDecorator $decorator): bool
    {
        $container = $this->container();
        if ($container === null) {
            return false;
        }
        $container->bind('cache', static function () use ($decorator): CacheManagerDecorator {
            return $decorator;
        });
        // isCache() なファサードは解決済みインスタンスを静的プロパティに保持するため、
        // あわせて破棄して次回アクセスからコンテナ経由で再解決させる
        (new \ReflectionProperty(Cache::class, 'instance'))->setValue(null, null);
        return true;
    }

    /**
     * インストールする前の環境チェック処理
     *
     * @return bool
     */
    public function checkRequirements()
    {
        return function_exists('curl_init')
            && version_compare(PHP_VERSION, '8.1.0', '>=')
            && self::isSupportedCore();
    }

    /**
     * 対応している本体の版か
     *
     * Ver. 3.2.40 以前は、ページキャッシュから返すときに CSRF トークンを埋め込んでも no-store へ上書きしないため、
     * Cloudflare-CDN-Cache-Control の TTL が残り、トークン入りの応答が Cloudflare にキャッシュされうる
     */
    public static function isSupportedCore(): bool
    {
        $version = defined('VERSION') ? constant('VERSION') : null;
        return is_string($version) && version_compare($version, self::MIN_CORE_VERSION, '>=');
    }

    /**
     * @return void
     */
    public function install()
    {
    }

    /**
     * @return void
     */
    public function uninstall()
    {
    }

    /**
     * @return bool
     */
    public function update()
    {
        return true;
    }

    /**
     * @return bool
     */
    public function activate()
    {
        return true;
    }

    /**
     * @return bool
     */
    public function deactivate()
    {
        return true;
    }
}
