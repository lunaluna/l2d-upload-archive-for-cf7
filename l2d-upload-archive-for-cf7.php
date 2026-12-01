<?php
/**
 * Plugin Name:       L2D Upload Archive for CF7
 * Plugin URI:        https://github.com/lunaluna/l2d-upload-archive-for-cf7
 * Description:       Contact Form 7 の添付ファイルを, 直接アクセスできない専用フォルダに保存してメディアに登録します. Flamingo が有効なら, 受信メッセージと紐づけます.
 * Version:           1.0.0
 * Requires at least: 7.1
 * Tested up to:      7.1.5
 * Requires PHP:      8.3
 * Requires Plugins:  contact-form-7
 * Author:            lunaluna_dev
 * Author URI:        https://profiles.wordpress.org/lunaluna_dev/
 * Update URI:        false
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       l2d-upload-archive-for-cf7
 *
 * Contact Form 7 だけでは, 添付ファイルは一時フォルダ(uploads/wpcf7_uploads/)に置かれ,
 * リクエストの終わりに消える. Flamingo の受信メッセージにも, ファイルの欄には
 * ハッシュ値しか残らない. このプラグインは, 最終送信のとき(wpcf7_submit)に
 * 添付ファイルを専用フォルダ uploads/l2d-cf7-uploads/ にコピーしてメディアに登録し,
 * Flamingo の欄の値をファイルの URL に置き換える.
 *
 * Requires at least は, 依存する Contact Form 7(6.2 系)の下限 7.1 に合わせている.
 * Flamingo は任意なので Requires Plugins には書かない. 無効なら, Flamingo 向けのフックが呼ばれないだけ.
 *
 * @package L2D_Upload_Archive_For_CF7
 */

defined( 'ABSPATH' ) || exit;

/**
 * このプラグインのメインファイルの絶対パス.
 *
 * 有効化のフックや plugin_basename() に渡すために使う.
 */
const L2DUACF7_FILE = __FILE__;

/**
 * 添付ファイルを置く専用フォルダの名前.
 *
 * アップロードのフォルダ(uploads)の直下に作る. メディアの _wp_attached_file がこの名前 + '/' で始まるかで,
 * このプラグインが保存した添付かを見分ける(独自の postmeta を足さないため).
 */
const L2DUACF7_DIR_NAME = 'l2d-cf7-uploads';

// ---------------------------------------------------------------------------
// 自動更新の登録.
//
// Contact Form 7 や Flamingo が無効でも, このプラグイン自身は更新できるようにしたいので,
// ほかの処理より前に, 条件なしで登録する.
// ---------------------------------------------------------------------------

$l2duacf7_updater_register = require __DIR__ . '/lib/l2d-updater/loader.php';
$l2duacf7_updater_register(
	array(
		'plugin_file' => __FILE__,
		'github_repo' => 'lunaluna/l2d-upload-archive-for-cf7',
		// uninstall.php で消すので, 名前を固定しておく.
		'cache_key'   => 'l2duacf7_github_release_cache',
	)
);
unset( $l2duacf7_updater_register );

// ---------------------------------------------------------------------------
// 機能ごとのファイルの読み込み.
//
// 各ファイルはフックを登録するだけなので, 読み込む順番に意味はない.
// ---------------------------------------------------------------------------

require_once __DIR__ . '/includes/storage.php';
require_once __DIR__ . '/includes/submission.php';
require_once __DIR__ . '/includes/flamingo.php';
require_once __DIR__ . '/includes/delivery.php';
require_once __DIR__ . '/includes/admin.php';
