# 変更履歴

このファイルの形式は [Keep a Changelog](https://keepachangelog.com/ja/1.1.0/) にもとづきます。リリースのとき、該当するバージョンの節が GitHub Release のリリースノートになります。

## [Unreleased]

## [1.0.0] - 2026-12-01

最初のリリースです。

### Added

- Contact Form 7 の添付ファイルを、最終送信のとき(`wpcf7_submit`)に、直接アクセスできない専用フォルダ `wp-content/uploads/l2d-cf7-uploads/年/月/` へランダムな名前でコピーし、メディアに登録する。確認画面のプラグイン(Confirm Plus for Contact Form 7)を使っていても、確認画面の段階では保存しない
- メディアのタイトルに送信者が付けた元のファイル名を、説明にフォームの名前・ID・送信日時を残す。WP Multibyte Patch が一時ファイルの名前を MD5 に変えても、元の名前を使う
- 保存しない条件: メールの送信の失敗以外のエラー、デモモード、`do_not_store`、「その他の設定」の `l2d_upload_archive: off`
- Flamingo との連携: 受信メッセージのファイルの欄の値をファイルの URL に置き換え、メディアの親を受信メッセージにし、詳細画面にサムネイルとリンクを出す。受信メッセージを完全に削除すると、保存したメディアとファイルも削除する
- ファイルの配信: `admin-post.php` を通し、Flamingo の受信メッセージを読めるユーザーにだけ渡す(権限はフィルター `l2duacf7_capability` で変えられる)。`nosniff`・`no-store` を付け、ダウンロードの名前は元のファイル名にする
- 権限の無いユーザーからの秘匿: メディアライブラリ・メディアの選択・REST API・編集と削除・フロント側の添付ページ・埋め込み・フィード・oEmbed
- 専用フォルダへの直接のアクセスが防げているかのチェック(サイトヘルスと管理画面のお知らせ)。取得できてしまうときは保存しない。確かめられないときも警告を出し、フィルター `l2duacf7_require_protection` で保存を止められる
- Store file uploads for Contact Form 7 が有効なら、停止を勧めるお知らせを出す
- GitHub Releases からの自動更新(lib/l2d-updater 1.3.1)
