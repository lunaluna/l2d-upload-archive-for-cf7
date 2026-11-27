<?php
/**
 * アンインストールの処理.
 *
 * 管理画面でプラグインを「削除」したときだけ呼ばれる. 無効化では呼ばれない.
 *
 * 消すのは, このプラグインが作ったキャッシュ(transient)だけ.
 * 保存した添付ファイルとメディアは消さない. 個人の情報を含むファイルの削除は,
 * 受信メッセージの削除など, 意図した操作でだけ行うべきなため.
 * 残ったメディアは, 普通のメディアとして管理画面から削除できる(配信の URL は使えなくなるので,
 * 必要なら先にダウンロードしておく).
 *
 * @package L2D_Upload_Archive_For_CF7
 */

// WordPress のアンインストールの流れ以外から, 直接呼ばれたときは何もしない.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// 直接のアクセスのチェックの結果(admin.php の L2DUACF7_PROTECTION_TRANSIENT).
// このファイルではプラグインの定数を使えないので, 文字列で書く.
delete_transient( 'l2duacf7_protection_check' );

// 自動更新が保存する GitHub の Release のキャッシュ(メインファイルの cache_key).
delete_site_transient( 'l2duacf7_github_release_cache' );
