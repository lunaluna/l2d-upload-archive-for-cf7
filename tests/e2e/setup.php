<?php
/**
 * 配信の HTTP の確認(delivery-http.mjs)で使うデータを作る, または消す.
 *
 * 開発用サイト(wp-env)で, WP-CLI の eval-file から実行する.
 *
 *     wp eval-file tests/e2e/setup.php setup
 *     wp eval-file tests/e2e/setup.php teardown
 *
 * setup は, 作ったものを JSON で標準出力に書く. teardown は, setup が作ったもの
 * (タイトルの先頭が L2DUACF7_E2E_MARK のメディアと, 確認用の編集者)を消す.
 *
 * @package L2D_Upload_Archive_For_CF7
 */

// WP-CLI の eval-file は, WordPress を読み込んだあとにこのファイルを実行する.
defined( 'ABSPATH' ) || exit;

/**
 * 確認用のメディアのタイトルの先頭に付ける印. teardown で探すのに使う.
 */
const L2DUACF7_E2E_MARK = '[l2duacf7-e2e]';

/**
 * 確認用の編集者のログイン名とパスワード. 開発用サイトだけで使う.
 */
const L2DUACF7_E2E_EDITOR = 'l2duacf7-e2e-editor';

/**
 * 前に作った確認用のデータを消す.
 *
 * @return void
 */
function l2duacf7_e2e_teardown() {
	$ids = get_posts(
		array(
			'post_type'        => 'attachment',
			'post_status'      => 'any',
			'posts_per_page'   => -1,
			'fields'           => 'ids',
			's'                => L2DUACF7_E2E_MARK,
			'suppress_filters' => true,
		)
	);

	foreach ( $ids as $id ) {
		if ( l2duacf7_is_own_attachment( $id ) ) {
			wp_delete_attachment( $id, true );
		}
	}

	$user = get_user_by( 'login', L2DUACF7_E2E_EDITOR );
	if ( $user ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user->ID );
	}
}

/**
 * ファイルの MD5 を返す. 応答の本文と比べるのに使う.
 *
 * @param string $path ファイルの絶対パス.
 * @return string MD5.
 */
function l2duacf7_e2e_md5( $path ) {
	return (string) md5_file( $path );
}

/**
 * 確認用のデータを作り, 中身を返す.
 *
 * - 画像: 日本語・引用符・セミコロンを含むタイトルにする(Content-Disposition の確認のため).
 *   元の画像(original_image)は, EXIF の回転などが無いと作られないので, 本体を複製して
 *   メタデータに書き足して作る. 配信してよいファイルの一覧に入るかを確かめるのが目的.
 * - テキスト: 画像でないファイルは attachment でダウンロードさせることの確認.
 * - 編集者: 権限の無いユーザーの確認.
 *
 * @return array 作ったもの.
 */
function l2duacf7_e2e_setup() {
	l2duacf7_e2e_teardown();

	$tmp = trailingslashit( get_temp_dir() ) . 'l2duacf7-e2e-' . wp_generate_password( 8, false );
	wp_mkdir_p( $tmp );

	// 画像. 小さすぎるとサムネイルが作られないので, 400x300 にする.
	$image_source = $tmp . '/photo.jpg';
	$image        = imagecreatetruecolor( 400, 300 );
	imagefill( $image, 0, 0, imagecolorallocate( $image, 30, 120, 200 ) );
	imagejpeg( $image, $image_source );

	$image_id = l2duacf7_store_file( $image_source );
	if ( is_wp_error( $image_id ) ) {
		WP_CLI::error( $image_id->get_error_message() );
	}
	wp_update_post(
		array(
			'ID'         => $image_id,
			// & は kses で &amp; として保存される. ダウンロードの名前で & に戻ることも確かめる.
			'post_title' => L2DUACF7_E2E_MARK . ' 見積書 "A" & B; 1.jpg',
		)
	);

	// 元の画像を作る(本体を複製して -orig を付ける).
	$main     = get_attached_file( $image_id );
	$original = preg_replace( '/\.jpg$/', '-orig.jpg', $main );
	copy( $main, $original );
	$meta                   = wp_get_attachment_metadata( $image_id );
	$meta['original_image'] = wp_basename( $original );
	wp_update_attachment_metadata( $image_id, $meta );

	// テキスト.
	$text_source = $tmp . '/memo.txt';
	file_put_contents( $text_source, "メモ\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- 確認用のファイル.
	$text_id = l2duacf7_store_file( $text_source );
	if ( is_wp_error( $text_id ) ) {
		WP_CLI::error( $text_id->get_error_message() );
	}
	wp_update_post(
		array(
			'ID'         => $text_id,
			'post_title' => L2DUACF7_E2E_MARK . ' memo.txt',
		)
	);

	$editor_password = wp_generate_password( 24, false );
	$editor_id       = wp_insert_user(
		array(
			'user_login' => L2DUACF7_E2E_EDITOR,
			'user_pass'  => $editor_password,
			'user_email' => L2DUACF7_E2E_EDITOR . '@example.com',
			'role'       => 'editor',
		)
	);
	if ( is_wp_error( $editor_id ) ) {
		WP_CLI::error( $editor_id->get_error_message() );
	}

	$meta  = wp_get_attachment_metadata( $image_id );
	$thumb = dirname( $main ) . '/' . $meta['sizes']['thumbnail']['file'];

	return array(
		'home'   => home_url( '/' ),
		'admin'  => array(
			'login'    => 'admin',
			'password' => 'password',
		),
		'editor' => array(
			'login'    => L2DUACF7_E2E_EDITOR,
			'password' => $editor_password,
		),
		'image'  => array(
			'id'       => $image_id,
			// 期待するダウンロードの名前の元. 保存したままの値の実体参照(&amp; など)を元の文字に戻したもの.
			'title'    => html_entity_decode( get_post_field( 'post_title', $image_id, 'raw' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'stored'   => get_post_field( 'post_title', $image_id, 'raw' ),
			'main'     => array(
				'url'    => l2duacf7_get_file_url( $image_id ),
				'md5'    => l2duacf7_e2e_md5( $main ),
				'length' => filesize( $main ),
			),
			'thumb'    => array(
				'url'    => l2duacf7_get_file_url( $image_id, $meta['sizes']['thumbnail']['file'] ),
				'md5'    => l2duacf7_e2e_md5( $thumb ),
				'length' => filesize( $thumb ),
				'suffix' => '-' . $meta['sizes']['thumbnail']['width'] . 'x' . $meta['sizes']['thumbnail']['height'],
			),
			'original' => array(
				'url'    => l2duacf7_get_file_url( $image_id, wp_basename( $original ) ),
				'md5'    => l2duacf7_e2e_md5( $original ),
				'length' => filesize( $original ),
			),
		),
		'text'   => array(
			'id'     => $text_id,
			'url'    => l2duacf7_get_file_url( $text_id ),
			'md5'    => l2duacf7_e2e_md5( get_attached_file( $text_id ) ),
			'length' => filesize( get_attached_file( $text_id ) ),
		),
	);
}

$l2duacf7_e2e_command = $args[0] ?? 'setup';

if ( 'teardown' === $l2duacf7_e2e_command ) {
	l2duacf7_e2e_teardown();
	WP_CLI::success( 'teardown' );
} else {
	echo wp_json_encode( l2duacf7_e2e_setup(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WP-CLI の出力.
}
