<?php
/**
 * PHPUnit の起動処理.
 *
 * テストは wp-env の tests-cli コンテナで, vendor/bin/phpunit で動かす前提(.wp-env.json).
 * WordPress のテスト用ライブラリは, コンテナにあるもの(環境変数 WP_TESTS_DIR)を使う.
 * PHPUnit と Yoast PHPUnit Polyfills は, Composer の開発用の依存(vendor/)で入れる.
 * wp-env 10 系のコンテナには, 8.4.0 と違って Polyfills が入っていないため
 * (2026-12-01 の CI で, ~/.composer/vendor/yoast/phpunit-polyfills が見つからずに失敗した).
 *
 * @package L2D_Upload_Archive_For_CF7
 */

$l2duacf7_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $l2duacf7_tests_dir ) {
	// wp-env の tests-cli コンテナでの既定の場所.
	$l2duacf7_tests_dir = '/wordpress-phpunit';
}

if ( ! file_exists( $l2duacf7_tests_dir . '/includes/functions.php' ) ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- コマンドラインへの出力.
	echo "WordPress のテスト用ライブラリが見つかりません: {$l2duacf7_tests_dir}" . PHP_EOL;
	exit( 1 );
}

// WordPress のテストの起動処理は Polyfills の場所を求めるので, 先に定数で渡す.
// 環境変数で指定されていればそれを使い, 無ければこのリポジトリの vendor/ の下を使う.
if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	$l2duacf7_polyfills = getenv( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' );
	if ( ! $l2duacf7_polyfills ) {
		$l2duacf7_polyfills = dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills';
	}
	// 定数の名前はコアのテスト用ライブラリ(includes/bootstrap.php)が決めているので, 接頭辞を付けられない.
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $l2duacf7_polyfills ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
}

require_once $l2duacf7_tests_dir . '/includes/functions.php';

/**
 * Contact Form 7・Flamingo・このプラグインを読み込む.
 *
 * テスト用のサイトではプラグインが有効化されていないので, ファイルを直接読み込む.
 * このプラグインは Contact Form 7 のフックに登録するので, Contact Form 7 を先に読む.
 * Flamingo が無い環境でも動くように, ファイルがあるときだけ読む.
 *
 * @return void
 */
function l2duacf7_tests_load_plugins() {
	$plugins = array(
		WP_PLUGIN_DIR . '/contact-form-7/wp-contact-form-7.php',
		WP_PLUGIN_DIR . '/flamingo/flamingo.php',
	);

	foreach ( $plugins as $plugin ) {
		if ( file_exists( $plugin ) ) {
			require_once $plugin;
		}
	}

	require dirname( __DIR__, 2 ) . '/l2d-upload-archive-for-cf7.php';
}
tests_add_filter( 'muplugins_loaded', 'l2duacf7_tests_load_plugins' );

require $l2duacf7_tests_dir . '/includes/bootstrap.php';

// テストの共通部分. WP_UnitTestCase を継承するので, WordPress のテストの起動処理のあとに読む.
require __DIR__ . '/includes/class-l2duacf7-test-base.php';
