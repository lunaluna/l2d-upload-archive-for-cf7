<?php
/**
 * 管理画面での確認とお知らせ.
 *
 * - 専用フォルダへの直接のアクセスが本当に防げているかを, 実際に HTTP で取りに行って確かめる.
 *   結果はサイトヘルスに出し, 防げていなければ管理画面のお知らせでも知らせる.
 *   防げていないと分かっている間は, storage.php が新しいファイルを保存しない.
 *   .htaccess は Apache でしか効かない. 本番の Web サーバーが nginx などだと, 置いても効かないため.
 * - Store file uploads for Contact Form 7 が有効なら, 二重に保存されるので, 停止を勧める.
 *
 * @package L2D_Upload_Archive_For_CF7
 */

defined( 'ABSPATH' ) || exit;

/**
 * 直接のアクセスのチェックの結果を保存する transient の名前.
 */
const L2DUACF7_PROTECTION_TRANSIENT = 'l2duacf7_protection_check';

/**
 * 直接のアクセスのチェックの結果を保存する期間(秒).
 *
 * 管理画面を開くたびに HTTP のリクエストを出さないためのもの.
 * 1 日は実測から決めた値ではなく, 運用上の目安(Web サーバーの設定は頻繁には変わらないため).
 * サイトヘルスの画面を開いたときは, 期間に関係なく取り直す.
 */
const L2DUACF7_PROTECTION_TTL = DAY_IN_SECONDS;

/**
 * Store file uploads for Contact Form 7 のメインファイル(プラグインのフォルダからの相対パス).
 *
 * 運用先の 1.3.0 で確認した名前.
 */
const L2DUACF7_STORE_FILE_UPLOADS_PLUGIN = 'store-file-uploads-for-contact-form-7/store-file-uploads-for-contact-form-7.php';

/**
 * 専用フォルダへの直接のアクセスが防げているかを, HTTP で取りに行って確かめる.
 *
 * 専用フォルダに, ランダムな中身のテキストファイルを置き, その URL を wp_remote_get() で取る.
 * 置いた中身がそのまま返ってきたら, 誰でも取れる(.htaccess が効いていない)と判断する.
 * 確かめたら, 置いたファイルは消す.
 *
 * リクエストの作り方は, コアのサイトヘルスのループバックのチェック(class-wp-site-health.php)に合わせる.
 * - 証明書の検証は, 認証情報を付けないときは https_local_ssl_verify(既定は false)に従う.
 *   開発環境の自己署名の証明書で失敗しないため. 認証情報を付けるときは必ず検証する.
 * - Basic 認証のかかったサイトでは, 今のリクエストの認証情報を付ける. ただし, コアと違って,
 *   確認用のファイルの URL が管理画面と同じオリジンの https で, 証明書を検証するときだけ付け, リダイレクトも追わない.
 *   uploads の URL は CDN などの別のオリジンになりうるので, 認証情報を外にも, 経路の途中にも渡さないため.
 * タイムアウトは wp_remote_get() の既定(5 秒)のまま. 独自の値は決めていない.
 *
 * @return array{status: string, code: int, message: string} 結果.
 *         status は 'protected'(防げている), 'exposed'(取れてしまう), 'unknown'(判断できない).
 */
function l2duacf7_run_protection_check() {
	$base_dir = l2duacf7_get_base_dir();
	$uploads  = wp_upload_dir( null, false );

	if ( '' === $base_dir || ! wp_mkdir_p( $base_dir ) || ! l2duacf7_write_protection_files( $base_dir ) ) {
		return array(
			'status'  => 'unknown',
			'code'    => 0,
			'message' => '専用フォルダか .htaccess を作れません.',
		);
	}

	$token = wp_generate_password( 32, false );
	// 名前もランダムにする. CDN などに前の結果が残っていても, 別の URL になるようにするため.
	$name = 'l2duacf7-check-' . strtolower( wp_generate_password( 12, false ) ) . '.txt';
	$path = $base_dir . '/' . $name;
	$url  = untrailingslashit( $uploads['baseurl'] ) . '/' . L2DUACF7_DIR_NAME . '/' . $name;

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- storage.php の .htaccess と同じ理由.
	if ( false === file_put_contents( $path, $token ) ) {
		return array(
			'status'  => 'unknown',
			'code'    => 0,
			'message' => '確認用のファイルを置けません.',
		);
	}

	$headers = array( 'Cache-Control' => 'no-cache' );
	// Basic 認証の情報は, 次の両方を満たすときだけ付ける.
	// - 今のリクエストと同じオリジン(scheme・host・port)の URL. CDN や upload_url_path で uploads の URL が
	// 別のオリジンになっていると, 認証情報が外に送られてしまうため.
	// - https の URL で, 証明書を必ず検証する(下の sslverify). http や, 検証しない https では,
	// 経路の途中で認証情報を読まれうるため(2026-12-01 の再レビューの指摘 3).
	// 付けないときに Basic 認証のかかったサイトだと 401 になり, 「確かめられない」になる(管理画面で警告が出る).
	$send_auth = isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] )
		&& 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) )
		&& l2duacf7_is_same_origin( $url, admin_url() );

	if ( $send_auth ) {
		// 認証情報は手を加えずに渡す必要がある. Basic 認証のヘッダーは base64 で作る. どちらもコアのサイトヘルスと同じ.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$headers['Authorization'] = 'Basic ' . base64_encode( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) . ':' . wp_unslash( $_SERVER['PHP_AUTH_PW'] ) );
	}

	$response = wp_remote_get(
		$url,
		array(
			'headers'     => $headers,
			// リダイレクトは追わない. 追うと, 転送先(別のオリジンかもしれない)に認証情報が渡りうるため.
			// リダイレクトの応答(3xx)は, 下で「判断できない」になる.
			'redirection' => 0,
			// 認証情報を付けるときは, 証明書を必ず検証する(自己署名の証明書なら接続に失敗し, 「確かめられない」になる).
			// 付けないときは, コアのループバックと同じく https_local_ssl_verify(既定は false)に従う.
			/** This filter is documented in wp-includes/class-wp-http-streams.php */
			'sslverify'   => $send_auth ? true : apply_filters( 'https_local_ssl_verify', false, $url ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- コアのフィルター.
		)
	);

	wp_delete_file( $path );

	if ( is_wp_error( $response ) ) {
		return array(
			'status'  => 'unknown',
			'code'    => 0,
			'message' => $response->get_error_message(),
		);
	}

	$code = (int) wp_remote_retrieve_response_code( $response );

	if ( 200 === $code && trim( wp_remote_retrieve_body( $response ) ) === $token ) {
		$status = 'exposed';
	} elseif ( 403 === $code || 404 === $code ) {
		$status = 'protected';
	} else {
		// 401(Basic 認証が通らない), 3xx(リダイレクト), 200 でも中身が違うときは, 判断できない.
		$status = 'unknown';
	}

	return array(
		'status'  => $status,
		'code'    => $code,
		'message' => '',
	);
}

/**
 * 2 つの URL が同じオリジン(scheme・host・port)かを返す.
 *
 * ポートが書かれていなければ, scheme の既定(http は 80, https は 443)とみなす.
 * scheme と host は, 大文字と小文字を区別しない.
 *
 * @param string $url  調べる URL.
 * @param string $base 比べる URL.
 * @return bool 同じオリジンなら true. どちらかが URL として読めなければ false.
 */
function l2duacf7_is_same_origin( $url, $base ) {
	$origins = array();

	foreach ( array( $url, $base ) as $value ) {
		$parts = wp_parse_url( (string) $value );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		$scheme    = strtolower( $parts['scheme'] );
		$port      = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		$origins[] = $scheme . '://' . strtolower( $parts['host'] ) . ':' . $port;
	}

	return $origins[0] === $origins[1];
}

/**
 * 直接のアクセスのチェックの結果を返す. 保存した結果があれば, それを使う.
 *
 * @param bool $refresh true なら, 保存した結果を使わずに取り直す.
 * @return array{status: string, code: int, message: string} 結果.
 */
function l2duacf7_get_protection_status( $refresh = false ) {
	if ( ! $refresh ) {
		$cached = get_transient( L2DUACF7_PROTECTION_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['status'] ) ) {
			return $cached;
		}
	}

	$result = l2duacf7_run_protection_check();
	set_transient( L2DUACF7_PROTECTION_TRANSIENT, $result, L2DUACF7_PROTECTION_TTL );

	return $result;
}

/**
 * サイトヘルスに, 直接のアクセスのチェックを足す.
 *
 * @param array $tests サイトヘルスのテスト.
 * @return array テスト.
 */
function l2duacf7_site_status_tests( $tests ) {
	$tests['direct']['l2duacf7_protection'] = array(
		'label' => __( 'お問い合わせの添付ファイルへの直接のアクセス', 'l2d-upload-archive-for-cf7' ),
		'test'  => 'l2duacf7_site_health_test',
	);

	return $tests;
}
add_filter( 'site_status_tests', 'l2duacf7_site_status_tests' );

/**
 * サイトヘルスのテストの結果を作る.
 *
 * サイトヘルスの画面は自分から開くものなので, 保存した結果を使わずに取り直す.
 *
 * @return array サイトヘルスの結果.
 */
function l2duacf7_site_health_test() {
	$check = l2duacf7_get_protection_status( true );

	$result = array(
		'label'       => __( 'お問い合わせの添付ファイルは, 直接のアクセスから守られています', 'l2d-upload-archive-for-cf7' ),
		'status'      => 'good',
		'badge'       => array(
			'label' => __( 'セキュリティ' ), // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- コアのバッジと同じ表記にする.
			'color' => 'blue',
		),
		'description' => '<p>' . esc_html__( 'L2D Upload Archive for CF7 が保存したファイルのフォルダに, URL で直接アクセスできないことを確かめました.', 'l2d-upload-archive-for-cf7' ) . '</p>',
		'actions'     => '',
		'test'        => 'l2duacf7_protection',
	);

	$folder = '<code>' . esc_html( 'wp-content/uploads/' . L2DUACF7_DIR_NAME . '/' ) . '</code>';

	if ( 'exposed' === $check['status'] ) {
		$result['label']          = __( 'お問い合わせの添付ファイルに, URL で直接アクセスできます', 'l2d-upload-archive-for-cf7' );
		$result['status']         = 'critical';
		$result['badge']['color'] = 'red';
		$result['description']    = '<p>' . sprintf(
			/* translators: %s: フォルダ. */
			esc_html__( '%s の .htaccess が効いていません(nginx などの Web サーバーでは .htaccess は読まれません). ファイル名はランダムですが, URL を知られると誰でも取得できます. そのため, 新しい添付ファイルの保存を止めています(メールの添付はそのまま届きます). Web サーバーの設定で, このフォルダへのアクセスを拒否してください. 拒否したあと, この画面を開き直すと, 保存が再開します.', 'l2d-upload-archive-for-cf7' ),
			$folder
		) . '</p><p>' . esc_html__( 'nginx の例:', 'l2d-upload-archive-for-cf7' ) . '</p><pre><code>' . esc_html( 'location ^~ /wp-content/uploads/' . L2DUACF7_DIR_NAME . '/ { deny all; }' ) . '</code></pre>';
	} elseif ( 'unknown' === $check['status'] ) {
		$result['label']          = __( 'お問い合わせの添付ファイルへの直接のアクセスを確かめられませんでした', 'l2d-upload-archive-for-cf7' );
		$result['status']         = 'recommended';
		$result['badge']['color'] = 'orange';
		$result['description']    = '<p>' . sprintf(
			/* translators: 1: フォルダ, 2: HTTP のステータスコード, 3: エラーの内容. */
			esc_html__( '%1$s のファイルを, サイト自身から取得して確かめようとしましたが, 判断できませんでした(ステータスコード: %2$d. %3$s). Basic 認証がかかっている場合などに起こります. ブラウザで, このフォルダのファイルが表示されないことを確かめてください.', 'l2d-upload-archive-for-cf7' ),
			$folder,
			(int) $check['code'],
			esc_html( (string) $check['message'] )
		) . '</p><p>' . (
			l2duacf7_require_protection()
				? esc_html__( 'フィルター l2duacf7_require_protection が true なので, 確かめられるまで添付ファイルの保存を止めています.', 'l2d-upload-archive-for-cf7' )
				: esc_html__( 'この状態でも添付ファイルは保存しています. 確かめられるまで保存を止めたいときは, フィルター l2duacf7_require_protection で true を返してください.', 'l2d-upload-archive-for-cf7' )
		) . '</p>';
	}

	return $result;
}

/**
 * 管理画面のお知らせを出す.
 *
 * - 直接のアクセスができてしまうとき: ファイルを見られるユーザーに, エラーとして出す.
 * - 確かめられないとき: ファイルを見られるユーザーに, 警告として出す.
 *   どちらも保存した結果を使い, 無ければ取り直す(1 日に 1 回ほど HTTP のリクエストが出る).
 * - Store file uploads for Contact Form 7 が有効なとき: プラグインを有効化できるユーザーに, 停止を勧める.
 *
 * @return void
 */
function l2duacf7_admin_notices() {
	if ( l2duacf7_current_user_can_view() ) {
		$check = l2duacf7_get_protection_status();

		if ( 'exposed' === $check['status'] ) {
			printf(
				'<div class="notice notice-error"><p><strong>[L2D Upload Archive for CF7]</strong> %1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'お問い合わせの添付ファイルのフォルダに, URL で直接アクセスできるため, 添付ファイルの保存を止めています(メールの添付はそのまま届きます). Web サーバーの設定で拒否してください.', 'l2d-upload-archive-for-cf7' ),
				esc_url( admin_url( 'site-health.php' ) ),
				esc_html__( 'サイトヘルスで詳しく見る', 'l2d-upload-archive-for-cf7' )
			);
		} elseif ( 'unknown' === $check['status'] ) {
			// 確かめられないときも, 実際には取得できてしまうかもしれないので, 常に知らせる(再レビューの指摘 2).
			printf(
				'<div class="notice notice-warning"><p><strong>[L2D Upload Archive for CF7]</strong> %1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html(
					l2duacf7_require_protection()
						? __( 'お問い合わせの添付ファイルのフォルダに, URL で直接アクセスできないことを確かめられないため, 添付ファイルの保存を止めています(メールの添付はそのまま届きます). ブラウザで直接の URL が拒否されることを確かめてください.', 'l2d-upload-archive-for-cf7' )
						: __( 'お問い合わせの添付ファイルのフォルダに, URL で直接アクセスできないことを確かめられませんでした. 添付ファイルは保存しています. ブラウザで直接の URL が拒否されることを確かめてください.', 'l2d-upload-archive-for-cf7' )
				),
				esc_url( admin_url( 'site-health.php' ) ),
				esc_html__( 'サイトヘルスで詳しく見る', 'l2d-upload-archive-for-cf7' )
			);
		}
	}

	if ( current_user_can( 'activate_plugins' ) && l2duacf7_is_store_file_uploads_active() ) {
		printf(
			'<div class="notice notice-warning"><p><strong>[L2D Upload Archive for CF7]</strong> %s</p></div>',
			esc_html__( 'Store file uploads for Contact Form 7 も有効になっています. 添付ファイルが二重に保存され, そちらは公開のフォルダに置かれます. Store file uploads for Contact Form 7 を停止してください.', 'l2d-upload-archive-for-cf7' )
		);
	}
}
add_action( 'admin_notices', 'l2duacf7_admin_notices' );

/**
 * Store file uploads for Contact Form 7 が有効かを返す.
 *
 * @return bool 有効なら true.
 */
function l2duacf7_is_store_file_uploads_active() {
	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	return is_plugin_active( L2DUACF7_STORE_FILE_UPLOADS_PLUGIN );
}
