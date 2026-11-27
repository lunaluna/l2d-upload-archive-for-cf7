<?php
/**
 * Admin.php のテスト.
 *
 * @package L2D_Upload_Archive_For_CF7
 */

/**
 * 直接のアクセスのチェック・サイトヘルス・お知らせを確かめる.
 *
 * HTTP のリクエストは pre_http_request で差し替える. 差し替えた応答は,
 * 要求された URL に置かれた確認用のファイルを読み, その中身を返すことができる.
 */
class L2DUACF7_Test_Admin extends L2DUACF7_Test_Base {

	/**
	 * 差し替える応答の作り方. 'echo'(置いたファイルの中身を返す), 'body', 'error' のどれか.
	 *
	 * @var array{mode: string, code: int, body: string}
	 */
	private $fake = array(
		'mode' => 'echo',
		'code' => 200,
		'body' => '',
	);

	/**
	 * 要求された URL.
	 *
	 * @var string[]
	 */
	private $requested = array();

	/**
	 * 各テストの前に, HTTP を差し替え, 保存した結果を消す.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->requested = array();
		add_filter( 'pre_http_request', array( $this, 'fake_http' ), 10, 3 );
		delete_transient( L2DUACF7_PROTECTION_TRANSIENT );
	}

	/**
	 * 各テストのあとに, HTTP の差し替えを外す.
	 *
	 * @return void
	 */
	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'fake_http' ), 10 );
		parent::tear_down();
	}

	/**
	 * HTTP の応答を差し替える.
	 *
	 * @param false|array $preempt 差し替える応答.
	 * @param array       $args    リクエストの引数.
	 * @param string      $url     URL.
	 * @return array|WP_Error 応答.
	 */
	public function fake_http( $preempt, $args, $url ) {
		$this->requested[] = $url;

		if ( 'error' === $this->fake['mode'] ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}

		$body = $this->fake['body'];
		if ( 'echo' === $this->fake['mode'] ) {
			// URL をファイルのパスに直して, 置いた中身を返す(.htaccess が効いていない状態).
			$uploads = wp_upload_dir( null, false );
			$path    = str_replace( $uploads['baseurl'], $uploads['basedir'], $url );
			$body    = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- ローカルのファイル.
		}

		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => $this->fake['code'],
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * 置いたファイルの中身が返ってきたら, 取れてしまう(exposed)と判断する.
	 *
	 * @return void
	 */
	public function test_exposed() {
		$result = l2duacf7_run_protection_check();

		$this->assertSame( 'exposed', $result['status'] );
		$this->assertCount( 1, $this->requested );
		$this->assertMatchesRegularExpression( '#/uploads/l2d-cf7-uploads/l2duacf7-check-[a-z0-9]{12}\.txt$#', $this->requested[0] );

		// 確認用のファイルは消す. .htaccess は残す.
		$this->assertSame( array(), glob( l2duacf7_get_base_dir() . '/l2duacf7-check-*' ) );
		$this->assertFileExists( l2duacf7_get_base_dir() . '/.htaccess' );
	}

	/**
	 * 応答ごとの判断.
	 *
	 * @return array[] 応答の作り方, ステータスコード, 中身, 判断.
	 */
	public function data_responses() {
		return array(
			'403'        => array( 'body', 403, 'Forbidden', 'protected' ),
			'404'        => array( 'body', 404, 'Not Found', 'protected' ),
			'401'        => array( 'body', 401, 'Unauthorized', 'unknown' ),
			'500'        => array( 'body', 500, 'Error', 'unknown' ),
			'200 で中身が違う' => array( 'body', 200, '<html>login</html>', 'unknown' ),
			'接続エラー'      => array( 'error', 0, '', 'unknown' ),
		);
	}

	/**
	 * 403 と 404 は防げている, それ以外は判断できない.
	 *
	 * @dataProvider data_responses
	 *
	 * @param string $mode     応答の作り方.
	 * @param int    $code     ステータスコード.
	 * @param string $body     中身.
	 * @param string $expected 判断.
	 * @return void
	 */
	public function test_responses( $mode, $code, $body, $expected ) {
		$this->fake = array(
			'mode' => $mode,
			'code' => $code,
			'body' => $body,
		);

		$this->assertSame( $expected, l2duacf7_run_protection_check()['status'] );
		$this->assertSame( array(), glob( l2duacf7_get_base_dir() . '/l2duacf7-check-*' ) );
	}

	/**
	 * 結果は保存し, 次からは HTTP を出さない. 取り直しを指定したときだけ出す.
	 *
	 * @return void
	 */
	public function test_status_is_cached() {
		$this->assertSame( 'exposed', l2duacf7_get_protection_status()['status'] );
		$this->assertSame( 'exposed', l2duacf7_get_protection_status()['status'] );
		$this->assertCount( 1, $this->requested );

		$this->fake['mode'] = 'body';
		$this->fake['code'] = 403;
		$this->assertSame( 'protected', l2duacf7_get_protection_status( true )['status'] );
		$this->assertCount( 2, $this->requested );
		$this->assertSame( 'protected', get_transient( L2DUACF7_PROTECTION_TRANSIENT )['status'] );
	}

	/**
	 * サイトヘルスにテストが登録され, 状態に合った結果を返す.
	 *
	 * @return void
	 */
	public function test_site_health() {
		$tests = apply_filters( 'site_status_tests', array( 'direct' => array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- コアのフィルター.
		$this->assertSame( 'l2duacf7_site_health_test', $tests['direct']['l2duacf7_protection']['test'] );

		$this->assertSame( 'critical', l2duacf7_site_health_test()['status'] );

		$this->fake = array(
			'mode' => 'body',
			'code' => 403,
			'body' => '',
		);
		$this->assertSame( 'good', l2duacf7_site_health_test()['status'] );

		$this->fake['code'] = 401;
		$this->assertSame( 'recommended', l2duacf7_site_health_test()['status'] );
	}

	/**
	 * 取れてしまうときは, 管理者にだけエラーのお知らせを出す.
	 *
	 * @return void
	 */
	public function test_notice_for_exposed() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringContainsString( 'notice-error', $this->notices() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertStringNotContainsString( 'notice-error', $this->notices() );

		set_transient(
			L2DUACF7_PROTECTION_TRANSIENT,
			array(
				'status'  => 'protected',
				'code'    => 403,
				'message' => '',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringNotContainsString( 'notice-error', $this->notices() );
	}

	/**
	 * Store file uploads for Contact Form 7 が有効なら, 停止を勧める.
	 *
	 * @return void
	 */
	public function test_notice_for_store_file_uploads() {
		set_transient(
			L2DUACF7_PROTECTION_TRANSIENT,
			array(
				'status'  => 'protected',
				'code'    => 403,
				'message' => '',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringNotContainsString( 'Store file uploads', $this->notices() );

		update_option( 'active_plugins', array( L2DUACF7_STORE_FILE_UPLOADS_PLUGIN ) );
		$this->assertStringContainsString( 'Store file uploads', $this->notices() );
	}

	/**
	 * お知らせの出力を返す.
	 *
	 * @return string HTML.
	 */
	private function notices() {
		ob_start();
		l2duacf7_admin_notices();
		return (string) ob_get_clean();
	}
}
