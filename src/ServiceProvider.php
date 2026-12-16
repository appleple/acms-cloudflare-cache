<?php

namespace Acms\Plugins\CloudflareCache;

use ACMS_App;
use Acms\Plugins\CloudflareCache\Services\Cache\CacheManagerDecorator;
use Acms\Plugins\CloudflareCache\Services\Config;
use Acms\Plugins\CloudflareCache\Services\Header\CacheHeaderRewriter;
use Acms\Plugins\CloudflareCache\Services\Purge\DryRunPurgeClient;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeClientInterface;
use Acms\Plugins\CloudflareCache\Services\Purge\PurgeQueue;
use Acms\Services\Cache\CacheTypeRegistry;
use Acms\Services\Common\HookFactory;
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
    public $version = '0.1.0';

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
     * @var string
     */
    public $desc = 'CMS のページキャッシュ削除に追随して、Cloudflare のキャッシュを削除します。';

    /**
     * サービスの初期処理（リクエストのたびに呼ばれるため登録だけを行う）
     *
     * @return void
     */
    public function init()
    {
        $this->registerAdminPage();

        // 試作（PoC）: キャッシュヘッダーの書き換え。資格情報がなくても動く。
        // TTL は試作用に .env の CLOUDFLARE_CACHE_ENTRY_TTL / CLOUDFLARE_CACHE_DEFAULT_TTL（未設定なら本体の s-maxage のまま）
        $entryTtl = env('CLOUDFLARE_CACHE_ENTRY_TTL');
        $defaultTtl = env('CLOUDFLARE_CACHE_DEFAULT_TTL');
        (new CacheHeaderRewriter(
            ctype_digit($entryTtl) ? (int) $entryTtl : null,
            ctype_digit($defaultTtl) ? (int) $defaultTtl : null
        ))->register();

        $config = Config::createFromEnvironment(function (): string {
            return $this->defaultHost();
        });
        if (!$config->isCredentialed()) {
            // .env に API Token / Zone ID が未設定の間は何もしない（安全側）
            return;
        }
        if (!$config->isAutoPurge()) {
            return;
        }

        $queue = new PurgeQueue($config, $this->createClient($config));

        // ページキャッシュ削除の全経路（管理画面のキャッシュクリア・POST 後の自動クリア・
        // 予約公開/掲載終了・cron の ClearScript）を漏れなく捕捉するため、Hook ではなく
        // 'cache' サービス自体をデコレータへ差し替える
        if (!$this->swapCacheService(new CacheManagerDecorator($queue, $this->cacheTypeRegistry()))) {
            if (class_exists('AcmsLogger')) {
                \AcmsLogger::warning('Cloudflare Cache: cache サービスの差し替えに失敗したため無効化しました');
            }
            return;
        }

        // Cache-Tag レスポンスヘッダの付与（タグパージ用）。発火には HOOK_ENABLE=1 が必要
        HookFactory::singleton()->attach('CloudflareCacheHook', new Hook($config));
    }

    /**
     * パージ用クライアントを作る
     *
     * TODO: Cloudflare API を呼ぶクライアントと、429 時の保存・再送を実装する（docs/requirements.md 4.4）。
     * それまでは設定に関わらず dry-run（ログ出力のみ）で動作する。
     */
    private function createClient(Config $config): PurgeClientInterface
    {
        return new DryRunPurgeClient();
    }

    /**
     * 管理画面の設定ページ（Twig・Ver. 3.2.24 以降）を登録する
     */
    private function registerAdminPage(): void
    {
        if (!defined('ADMIN') || ADMIN !== 'app_' . $this->menu) {
            return;
        }
        Twig::addTemplatePath(PLUGIN_LIB_DIR . 'CloudflareCache/template', 'cloudflare-cache');
        $inject = InjectTemplate::singleton();
        $inject->add('admin-main', static function (): string {
            return Twig::renderTemplate('@cloudflare-cache/admin/main.twig');
        });
        $inject->add('admin-topicpath', PLUGIN_DIR . 'CloudflareCache/template/admin/topicpath.html');
    }

    /**
     * 本体のキャッシュ種別レジストリ（3.2.42 以降の 'cache.types'）。それ以前の本体では null
     */
    private function cacheTypeRegistry(): ?CacheTypeRegistry
    {
        $container = (new \ReflectionProperty(Facade::class, 'container'))->getValue();
        if (!$container instanceof Container || !$container->exists('cache.types')) {
            return null;
        }
        $registry = $container->make('cache.types');
        return $registry instanceof CacheTypeRegistry ? $registry : null;
    }

    /**
     * 対象ホスト名が未設定のときに使う、現在のブログのドメイン
     */
    private function defaultHost(): string
    {
        if (!defined('BID') || !class_exists('ACMS_RAM')) {
            return '';
        }
        $domain = \ACMS_RAM::blogDomain(BID);
        return is_string($domain) ? strtolower($domain) : '';
    }

    /**
     * コンテナの 'cache' サービスをデコレータへ差し替える
     *
     * bind + Closure での再登録にしているのは、singleton 登録だと解決済みインスタンスの
     * キャッシュが残っていた場合に差し替えが反映されないため（Akamai Fast Purge と同じ手順）。
     */
    private function swapCacheService(CacheManagerDecorator $decorator): bool
    {
        $container = (new \ReflectionProperty(Facade::class, 'container'))->getValue();
        if (!$container instanceof Container) {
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
            && version_compare(PHP_VERSION, '8.1.0', '>=');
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
