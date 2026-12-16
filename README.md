# Cloudflare Cache for a-blog cms

> 開発中（v0.1.0 試作）。キャッシュヘッダーの書き換えは試作段階で、パージは dry-run（ログ出力のみ）で動作します。

a-blog cms を Cloudflare で配信するときの、キャッシュヘッダー（エントリー詳細とそれ以外で CDN の TTL を分ける）とキャッシュの削除（パージ）を扱う拡張アプリです。

## 仕組み

- レスポンスに `Cache-Tag: bid-N,eid-N` ヘッダを付与し、CMS のページキャッシュと同じ粒度で Cloudflare のキャッシュを削除します（Cloudflare はこのヘッダをエッジで取り除くため、訪問者には届きません）
- DI コンテナの `cache` サービスをデコレータに差し替え、ページキャッシュの削除を横取りします。管理画面のキャッシュクリア・投稿後の自動クリア・予約公開/掲載終了・cron の ClearScript を含む全経路に追随します
- 1 リクエスト中の削除は、シャットダウン時に 1 回の API コールへまとめます
- ページキャッシュの全削除、または 100 タグを超える削除は、設定したホスト名単位のパージ 1 回にまとめます

## 動作要件

- a-blog cms 3.2.24 以上 / PHP 8.1 以上 / ext-curl
- `config.server.php` で `HOOK_ENABLE` を `1`（`Cache-Tag` ヘッダ付与に必要）
- 対象サイトが Cloudflare でプロキシされていること

## 設定

### .env（秘密情報）

```dotenv
# API Token（権限は Zone > Cache Purge のみ。Global API Key は使わない）
CLOUDFLARE_API_TOKEN=
# 対象ゾーンの Zone ID
CLOUDFLARE_ZONE_ID=
```

`.env` はリポジトリにコミットしないでください。未設定の間、プラグインは何もしません。

### 管理画面

拡張アプリの「Cloudflare Cache 設定」で、自動パージのモード、対象ホスト名（未入力ならブログのドメイン）、タグの接頭辞、dry-run を設定します。

| 自動パージ | Cloudflare で消えるもの |
|---|---|
| すべて（既定） | CMS のページキャッシュ削除に合わせて消す（エントリー単位・ブログ単位のタグ、全削除はホスト名単位） |
| エントリーのみ | 保存・公開・非公開・ゴミ箱にしたエントリーの詳細ページだけ。CMS のキャッシュクリア設定に関係なく、一覧などは有効期限まで残る |
| オフ | 自動では消さない。管理画面の緊急パージだけを使う |

> CMS の「投稿時のキャッシュクリア対象」の既定値は `all` です。「すべて」のままだとエントリーを保存するたびにホスト名単位で全ページが消えるため、アクセスの多いサイトではヒット率が下がることがあります。その場合は「エントリーのみ」にし、エントリーのページだけ TTL を長くする運用を検討してください。

> cron（`cron/example.php` などの CLI 実行）では拡張アプリが読み込まれないため、cron の中でページキャッシュを消しても Cloudflare には反映されません。

## 開発

```bash
composer install
```

```bash
ln -s /path/to/cloudflare-cache/src /path/to/ablogcms/extension/plugins/CloudflareCache
```

```bash
# ACMS_ROOT は a-blog cms 本体のルート。コアのパスは phpstan.neon（gitignore 済み）で上書きする
ACMS_ROOT=/path/to/ablogcms composer check
```

## リリース

バージョンの正は `src/ServiceProvider.php` の `$version` です。

```bash
composer package             # build/CloudflareCache.zip を生成
composer release:patch       # bump + コミット + v* タグ作成（push は手動）
```
