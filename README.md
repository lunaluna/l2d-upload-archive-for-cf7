# L2D Upload Archive for CF7

Contact Form 7 の添付ファイルを、直接アクセスできない専用フォルダに保存してメディアに登録するプラグインです。Flamingo が有効なら、受信メッセージにファイルの URL を保存し、受信メッセージと紐づけます。

- バージョン: 1.0.0
- プラグインのスラッグ: `l2d-upload-archive-for-cf7`
- 必要なもの: WordPress 7.1 以降、PHP 8.3 以降、Contact Form 7。Flamingo は任意です
- 動作確認: WordPress 7.1.5
- 変更履歴: [CHANGELOG.md](CHANGELOG.md)

## 保存のしかた

- ファイルの欄(`file` タグ)があるフォームすべてが対象です。設定画面はありません。
- 保存するのは、最終送信のときだけです。Contact Form 7 の `wpcf7_submit` に優先度 9 で登録しています。
  - 確認画面のプラグイン(Confirm Plus for Contact Form 7)を使っていても、確認画面の段階では保存しません。確認画面への送信のときは、そのプラグインが `wpcf7_submit` の処理をすべて外すためです。
  - Contact Form 7 の Flamingo への保存(同じフックの優先度 10)より前に動きます。
- 保存先は `wp-content/uploads/l2d-cf7-uploads/年/月/` です。ファイル名は、小文字の英数字 20 文字のランダムな名前になります。元のファイル名は、メディアのタイトルに残ります。
- メディアの説明には、フォームの名前・ID・送信日時を書きます。
- 作る画像のサイズは thumbnail と medium だけです(フィルター `l2duacf7_image_sizes` で変えられます)。大きい画像も縮小せず、送られてきたままのファイルを本体にします。
- 保存に失敗しても、送信そのものは止めません。PHP のエラーログに `[L2D Upload Archive for CF7]` で始まる行を書きます。

### 保存する条件

| 送信の状態・設定 | 保存 |
| --- | --- |
| メールの送信に成功(`mail_sent`) | する |
| メールの送信に失敗(`mail_failed`) | する(送信者の手元にしか無いファイルなので残す) |
| スパム(`spam`) | しない(Contact Form 7 がファイルを受け取る前に判定するので、添付が無い) |
| 入力エラー・同意なし・中断(`validation_failed`・`acceptance_missing`・`aborted`) | しない |
| デモモード(`demo_mode: on`) | しない |
| `do_not_store: true`、または `consent_for:storage` のチェックが無い | しない(Flamingo への保存と同じ扱い) |
| 「その他の設定」に `l2d_upload_archive: off` | しない(`false`・`0` でも止まります) |
| ファイルが付いていない | しない |
| 専用フォルダに URL で直接アクセスできる(下の「直接のアクセスが防げているかのチェック」で「取得できてしまう」) | しない(メールの添付はそのまま届く) |
| 直接のアクセスを防げているか確かめられない、かつフィルター `l2duacf7_require_protection` が true | しない(既定の false なら保存する) |

フォームごとに止めたいときは、そのフォームの「その他の設定」に次の 1 行を書きます。

```text
l2d_upload_archive: off
```

## Flamingo との連携

Flamingo が有効なときだけ動きます。Flamingo が無くても、ファイルの保存はできます。

- 受信メッセージのファイルの欄の値を、Contact Form 7 が入れるハッシュ値から、ファイルを取り出す URL に置き換えます。ファイルが 1 つなら文字列、複数なら配列です。受信メッセージの一覧・CSV・検索にも、この URL が出ます。保存できなかった欄は、ハッシュ値のまま残ります。
- 保存したメディアの親(`post_parent`)を、受信メッセージにします。
- 受信メッセージの詳細画面では、URL をサムネイルとファイル名のリンクにして表示します。
- 受信メッセージを**完全に削除**すると、子のメディアのうち、このプラグインが保存したものを、ファイル(サイズ別の画像を含む)ごと削除します。ゴミ箱に移しただけでは削除しません。ゴミ箱を空にする・プライバシーのデータ消去・Flamingo の定期削除も、完全な削除として扱います。

ファイルを取り出す URL は次の形です。

```text
/wp-admin/admin-post.php?action=l2duacf7_file&id={メディアの ID}&f={年}/{月}/{ファイル名}
```

`f` を最後に置き、`/` の後ろがファイル名になるようにしています。コアの `image_downsize()` は URL の最後の `/` より後ろをサイズ別のファイル名に置き換えて URL を作るので、この形ならサムネイルの URL も正しく作れます。

## ファイルを見られる人

保存したファイルを見られるのは、**Flamingo の受信メッセージを読めるユーザー**だけです(ログイン中のユーザーに限ります)。

- Flamingo が有効なら、権限 `flamingo_edit_inbound_messages`(受信メッセージの一覧を見る権限)で判定します。Flamingo の既定では `edit_users`(管理者)です。サイトのプラグインが Flamingo のフィルター `flamingo_map_meta_cap` で編集者にも受信メッセージを開放していれば、編集者もファイルを見られます。受信メッセージは読めるのに添付ファイルだけ見られない、ということが起きないようにするためです。
- Flamingo が無効なら、`edit_users` で判定します。
- 権限はフィルター `l2duacf7_capability` で変えられます。

```php
// 例: 編集者にも見せる.
add_filter( 'l2duacf7_capability', fn() => 'edit_others_posts' );
```

- ファイルは、上の URL(`admin-post.php`)を通して PHP から渡します。権限が無ければ 403、URL の `f` がそのメディアのファイル(本体・サイズ別の画像・元の画像)と一致しなければ 404 です。権限が無いときは、ファイルがあってもなくても 403 にします。
- ファイルの直接の URL(`/wp-content/uploads/l2d-cf7-uploads/...`)は、専用フォルダの `.htaccess` で拒否します(Apache のとき)。
- メディアの URL(`wp_get_attachment_url()`)は、配信の URL に差し替えます。メディアライブラリのサムネイルも、この URL で表示されます。
- 権限の無いユーザーには、次のことをさせません。
  - メディアライブラリ(グリッド表示・一覧表示)とメディアの選択に表示する
  - REST API(`/wp/v2/media`)の一覧に含める。1 件の取得・更新・削除は 404 にする
  - メディアを編集・削除する
  - フロント側で見る。添付ページ(`?attachment_id=N`)・埋め込み(`?embed=true`)は 404 にし、フィード・検索・ほかのプラグインが `WP_Query` で作る一覧(サイトマップなど)からも除きます。元のファイル名(人名が入ることもあります)とフォームの名前を見せないためです
- oEmbed(`/wp-json/oembed/1.0/embed`)では、権限のあるユーザーにも、このプラグインのメディアを無いものとして 404 を返します。埋め込んだ結果は投稿の本文に残り、誰でも見られるためです
- `get_posts()` のように `suppress_filters` が true の問い合わせは、フロント側の除外を通りません。ほかのプラグインがこの方法でメディアを一覧にする場合は、個別に確かめてください
- 応答のヘッダーは、`Content-Type`(ファイルの種類)、`X-Content-Type-Options: nosniff`、`Content-Disposition`(画像は `inline`、それ以外は `attachment`)です。ファイル名は、送信者が付けた名前(メディアのタイトル)を `filename*` に UTF-8 で入れ、`filename` には古いクライアント向けに ASCII の英数字だけの名前を入れます。日本語などの文字を除いたときは、重ならないように末尾にメディアの ID を付けます(例: `見積書.jpg` → `file-123.jpg`、サムネイルは `file-123-150x150.jpg`。`memo.txt` のような ASCII だけの名前はそのまま)。`Cache-Control` は、`admin-post.php` が送る `no-store, private` などのままにしています。

**注意:** 権限のある管理者が、このプラグインのメディアを投稿に挿入すると、公開側では 403 になり画像が表示されません。ファイルが漏れることはありません。

### 直接のアクセスが防げているかのチェック

`.htaccess` は Apache でしか効きません。nginx などでは、専用フォルダのファイルに URL で直接アクセスできてしまいます(ファイル名はランダムなので、URL を知られない限り取得はされません)。そこで、実際に防げているかを、サイト自身から HTTP で取りに行って確かめます。

- 専用フォルダに、ランダムな中身の確認用のファイル(`l2duacf7-check-*.txt`)を置き、その URL を `wp_remote_get()` で取得します。確かめたら、確認用のファイルは消します。
- Basic 認証のかかったサイトでは、今のリクエストの認証情報を付けて取得します。ただし、次の両方を満たすときだけです。
  - 確認用のファイルの URL が、管理画面と同じオリジン(scheme・host・port)。CDN や `upload_url_path` で uploads の URL が別のオリジンになっていても、認証情報を外に送らないためです。
  - URL が https で、証明書を検証できる。認証情報を付けるときは、証明書を必ず検証します(自己署名の証明書だと接続に失敗します)。http や検証しない https では、経路の途中で認証情報を読まれうるためです。

  認証情報を付けられないときは 401 などになり、「確かめられない」になります。リダイレクトも追いません(3xx は「確かめられない」になります)。認証情報を付けない確認での証明書の検証は、コアの `https_local_ssl_verify`(既定は false)に従います。
- 結果は、**サイトヘルス**(ツール > サイトヘルス)に出します。

| 取得の結果 | サイトヘルス | 管理画面のお知らせ | 添付ファイルの保存 |
| --- | --- | --- | --- |
| 置いた中身がそのまま返る(200) | 致命的な問題(取得できてしまう) | ファイルを見られるユーザーに、エラーとして出す | しない |
| 403 / 404 | 良好 | 出さない | する |
| 401(Basic 認証など)・3xx(リダイレクト)・200 だが中身が違う・接続できない・そのほか | おすすめの改善(確かめられない) | ファイルを見られるユーザーに、警告として出す | する(`l2duacf7_require_protection` が true ならしない) |

- 結果は 1 日保存し(transient `l2duacf7_protection_check`)、管理画面のお知らせと保存の前の確認ではそれを使います。サイトヘルスの画面を開いたときは、毎回取り直します。1 日は、実測で決めた値ではなく運用上の目安です。
- 保存してある結果が無いときは、フォームの送信の途中で確かめます(1 日に 1 回ほど)。そのぶん送信の応答が遅くなります(最大で `wp_remote_get()` の既定のタイムアウトの 5 秒)。
- 「確かめられない」ときに既定で保存するのは、止めると、サイト自身への HTTP が通らないサーバーや Basic 認証のかかったサイトで、まったく保存されなくなるためです。その代わり、管理画面で常に警告を出します。確かめられるまで保存を止めたいサイトでは、次のフィルターで true を返します。

```php
// 「防げている」と確かめられたときだけ保存する.
add_filter( 'l2duacf7_require_protection', '__return_true' );
```

- このチェックは、サイト自身から 1 つの URL を取りに行くだけです。CDN や別の経路を通ると結果が違うことや、Web サーバーの設定を変えてから最大 1 日は前の結果が使われることがあります。公開したあとと、Web サーバーや CDN の設定を変えたあとは、次の手順で、外から直接取れないことを確かめてください。
  1. 管理画面で受信メッセージを開き、添付ファイルの URL の `f=` の値(例: `2026/12/abcdefghij0123456789.jpg`)を控える
  2. ログインしていないブラウザ(シークレットウィンドウなど)で、`https://{サイト}/wp-content/uploads/l2d-cf7-uploads/{控えた値}` を開く
  3. 403 か 404 になれば防げています。画像やファイルが表示されたら、Web サーバーの設定で拒否してください
  4. 確かめたら、サイトヘルスの画面を開き直して、チェックの結果も取り直す
- 「取得できてしまう」で保存を止めているときは、Web サーバーの設定を直したあと、サイトヘルスの画面を開き直すと結果が取り直され、保存が再開します。
- 取得できてしまうときは、Web サーバーの設定で拒否してください。nginx の例:

```nginx
location ^~ /wp-content/uploads/l2d-cf7-uploads/ { deny all; }
```

- wp-env では、コンテナの中からサイトの URL(`localhost:8895`)に届かないので、「確かめられない」になります。

## ほかのプラグインとの関係

- **Store file uploads for Contact Form 7** が有効なら、添付ファイルが二重に保存されます(そちらは公開のフォルダに置かれます)。プラグインを有効化できるユーザーに、停止を勧めるお知らせを出します。

## アンインストール

管理画面でプラグインを削除すると、このプラグインのキャッシュ(transient の `l2duacf7_protection_check` と、自動更新の `l2duacf7_github_release_cache`)だけを消します。

**保存した添付ファイルとメディアは消しません。** 個人の情報を含むファイルの削除は、受信メッセージの削除など、意図した操作でだけ行うべきだからです。プラグインを削除すると配信の URL は使えなくなるので、ファイルが必要なら先にダウンロードしてください。残ったメディアは、普通のメディアとして管理画面から削除できます。

## 開発

### コーディング規約のチェック

PHPCS(WordPress Coding Standards)と PHPCompatibilityWP を Composer の開発用の依存で入れています。設定は `phpcs.xml.dist` です。`lib/l2d-updater/`(git subtree で取り込んだ自動更新のライブラリ)は対象外です。

```sh
composer install
composer lint                # PHPCS(WordPress)
vendor/bin/phpcs --standard=PHPCompatibilityWP --runtime-set testVersion 8.3- --extensions=php --ignore='*/vendor/*' .
```

### CI(GitHub Actions)

`.github/workflows/ci.yml` が、main への push と PR で次をチェックします。

- PHP の構文チェック(PHP 8.3 と 8.4)
- PHPCS(WordPress)
- PHPCompatibilityWP(PHP 8.3 以降)
- PHPUnit の統合テスト(wp-env。下の「テスト」)
- 配信の HTTP の確認(wp-env の開発用のサイト。下の「テスト」)
- シェルスクリプトの構文チェックと、配布用の ZIP を作れるか

### 自動更新のライブラリ

`lib/l2d-updater/` は [lunaluna/l2d-wp-github-update-lib](https://github.com/lunaluna/l2d-wp-github-update-lib) の `dist-1.3.1` を git subtree で取り込んだものです。直接編集せず、更新するときは次のように取り込みます。

```sh
git subtree pull --prefix=lib/l2d-updater https://github.com/lunaluna/l2d-wp-github-update-lib.git dist-x.y.z --squash
```

### リリース

1. プラグインのヘッダーの `Version:` と、この README の「バージョン」を新しいバージョンにする
2. `CHANGELOG.md` に `## [x.y.z] - 日付` の節を書く(この節がリリースノートになる)
3. main にマージしてから、**`v` を付けない**タグ(例: `1.0.0`)を push する
4. `.github/workflows/release.yml` が配布用の ZIP を作り、**下書き(draft)**の GitHub Release を作る
5. Release に添付された ZIP の中身を確かめてから、`gh release edit <タグ> --draft=false` で公開する

配布用の ZIP は、手元でも `bash bin/build-zip.sh` で作れます。ZIP に入れないファイルは `.distignore` に書きます。

## テスト

### PHPUnit の統合テスト

`tests/phpunit/` にあります。wp-env(Docker)の tests-cli コンテナで動かします。WordPress のテスト用ライブラリはコンテナにあるものを、PHPUnit と Yoast PHPUnit Polyfills は Composer の開発用の依存(`vendor/`)を使うので、先に `composer install` が要ります。wp-env 10 系のコンテナには Polyfills が入っていないためです。wp-env 10.39.0 で動作を確認しています(手元・CI とも)。

```sh
composer install
wp-env start
wp-env run tests-cli --env-cwd=wp-content/plugins/l2d-upload-archive-for-cf7 -- vendor/bin/phpunit -c phpunit.xml.dist
```

- 環境は `.wp-env.json` で決めています。WordPress 7.1.5・Contact Form 7 6.2.4.1・Flamingo 2.6.4・PHP 8.3 で、プラグインのヘッダーの `Tested up to` と運用先の版に合わせています。
- `plugins` は Contact Form 7 → Flamingo → このプラグインの順に並べています。このプラグインはヘッダーの `Requires Plugins` で Contact Form 7 を求めるので、先に並べると wp-env が有効化に失敗します。
- ポートは、既定の 8888/8889 とぶつからないよう、8895(開発用のサイト)と 8896(テスト用のサイト)にしています。
- CI(`.github/workflows/ci.yml` の `phpunit` ジョブ)でも、同じ `.wp-env.json` と wp-env 10.39.0 で動かします。以前手元で使っていた 8.4.0 は v1 の `docker-compose` コマンドを呼び、GitHub の ubuntu-24.04 のランナー(v2 の `docker compose` しか無い)では起動できません。

### 配信の HTTP の確認

PHPUnit は、渡すファイルを決める関数の戻り値までしか確かめられません。`tests/e2e/delivery-http.mjs` は、wp-env の開発用のサイト(ポート 8895)に実際にリクエストを送り、配信の応答を確かめます。依存はありません(Node 18 以降)。

```sh
wp-env start
node tests/e2e/delivery-http.mjs
```

- `tests/e2e/setup.php`(WP-CLI の `eval-file`)で、確認用のメディア(画像・テキスト)と編集者を作り、終わったら消します。管理者は wp-env の既定の `admin` / `password` を使います。
- 確かめること:
  - ステータス: ログインしていない・編集者は 403、管理者は 200
  - ヘッダー: `Content-Type`・`Content-Length`・`nosniff`・`Cache-Control`(`no-store`・`private`)・`Content-Disposition`。ファイル名には、日本語・引用符・`&`・`;` を含むタイトルを使います
  - 本文: 本体・サムネイル・元の画像・テキストが、ファイルと一致すること
  - HEAD は本文なし、POST はクエリ文字列があれば GET と同じ
  - 404 になるもの: 一覧に無いファイル名、さかのぼるパス、`.htaccess`、ほかのメディアの ID、`f` や `id` が配列、`f` が空。同じ名前のクエリが重なったときは、PHP のとおり後ろの値を使います
- テキストの `Content-Type` は `text/plain;charset=UTF-8` になります。PHP が `text/*` に文字コードを自動で付けるためです(`default_charset`)。

## ライセンス

GPL-2.0-or-later
