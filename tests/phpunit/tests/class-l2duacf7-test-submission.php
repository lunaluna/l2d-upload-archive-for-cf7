<?php
/**
 * Submission.php のテスト.
 *
 * @package L2D_Upload_Archive_For_CF7
 */

/**
 * 送信の状態ごとに, 保存する・しないを確かめる.
 *
 * Contact Form 7 の送信のインスタンスは $_FILES と move_uploaded_file() を使うので,
 * コマンドラインのテストでは作れない. そこで, インスタンスから取り出した値を受け取る
 * l2duacf7_process_submission() を直接呼んで確かめる.
 */
class L2DUACF7_Test_Submission extends L2DUACF7_Test_Base {

	/**
	 * 各テストのあとに, このリクエストで保存した記録を空に戻す.
	 *
	 * @return void
	 */
	public function tear_down() {
		l2duacf7_stored_attachments( array() );
		parent::tear_down();
	}

	/**
	 * Contact Form 7 の Flamingo への保存(優先度 10)より前の, 優先度 9 で登録している.
	 *
	 * @return void
	 */
	public function test_hooked_before_flamingo() {
		$this->assertSame( 9, has_action( 'wpcf7_submit', 'l2duacf7_on_submit' ) );
		$this->assertSame( 10, has_action( 'wpcf7_submit', 'wpcf7_flamingo_submit' ) );
	}

	/**
	 * 状態ごとの, 保存する・しない.
	 *
	 * @return array[] 状態, 保存するか.
	 */
	public function data_statuses() {
		return array(
			'mail_sent'          => array( 'mail_sent', true ),
			'mail_failed'        => array( 'mail_failed', true ),
			'spam'               => array( 'spam', false ),
			'validation_failed'  => array( 'validation_failed', false ),
			'acceptance_missing' => array( 'acceptance_missing', false ),
			'aborted'            => array( 'aborted', false ),
		);
	}

	/**
	 * 状態が mail_sent か mail_failed のときだけ保存する.
	 *
	 * @dataProvider data_statuses
	 *
	 * @param string $status 送信の状態.
	 * @param bool   $stores 保存するなら true.
	 * @return void
	 */
	public function test_statuses( $status, $stores ) {
		$form   = $this->make_form();
		$stored = l2duacf7_process_submission(
			$form,
			array( 'status' => $status ),
			array( 'product-photo' => array( $this->make_image( 'a.jpg', 50, 50 ) ) ),
			false
		);

		if ( $stores ) {
			$this->assertCount( 1, $stored['product-photo'] );
			$this->assertTrue( l2duacf7_is_own_attachment( $stored['product-photo'][0] ) );
		} else {
			$this->assertSame( array(), $stored );
		}
	}

	/**
	 * 保存したメディアの説明に, フォームの名前と ID が入る.
	 *
	 * @return void
	 */
	public function test_description_has_form() {
		$form   = $this->make_form();
		$stored = l2duacf7_process_submission(
			$form,
			array( 'status' => 'mail_sent' ),
			array( 'product-photo' => array( $this->make_image( 'a.jpg', 50, 50 ) ) ),
			false
		);

		$content = get_post( $stored['product-photo'][0] )->post_content;
		$this->assertStringContainsString( 'テストのフォーム(ID: ' . $form->id() . ')', $content );
	}

	/**
	 * WP Multibyte Patch のように sanitize_file_name() が日本語の名前を MD5 に変えても,
	 * メディアのタイトルは送信者が付けた名前になる.
	 *
	 * CF7 の wp_unique_filename() と同じく, wpcf7_upload_file_name を通したあとに
	 * sanitize_file_name() で一時ファイルの名前を決めて, その名前のファイルを渡す.
	 *
	 * @return void
	 */
	public function test_title_survives_multibyte_rename() {
		$md5 = static function ( $name ) {
			$ext = pathinfo( $name, PATHINFO_EXTENSION );
			$raw = pathinfo( $name, PATHINFO_FILENAME );
			return preg_match( '/[^\x00-\x7F]/', $raw ) ? md5( $raw ) . '.' . $ext : $name;
		};
		add_filter( 'sanitize_file_name', $md5 );

		// CF7 の includes/file.php と同じ順番: フィルター → sanitize_file_name().
		$original = apply_filters( 'wpcf7_upload_file_name', '商品の写真.jpg', '商品の写真.jpg', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- CF7 のフィルター.
		$tmp_name = sanitize_file_name( $original );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}\.jpg$/', $tmp_name );

		$stored = l2duacf7_process_submission(
			$this->make_form(),
			array( 'status' => 'mail_sent' ),
			array( 'product-photo' => array( $this->make_image( $tmp_name, 50, 50 ) ) ),
			false
		);

		remove_filter( 'sanitize_file_name', $md5 );

		$this->assertSame( '商品の写真.jpg', get_the_title( $stored['product-photo'][0] ) );
	}

	/**
	 * 対応が無いファイル(フィルターを通っていない)は, ファイルの名前をタイトルにする.
	 *
	 * @return void
	 */
	public function test_title_falls_back_to_file_name() {
		$stored = l2duacf7_process_submission(
			$this->make_form(),
			array( 'status' => 'mail_sent' ),
			array( 'product-photo' => array( $this->make_image( 'not-remembered.jpg', 50, 50 ) ) ),
			false
		);

		$this->assertSame( 'not-remembered.jpg', get_the_title( $stored['product-photo'][0] ) );
	}

	/**
	 * 欄が複数・ファイルが複数でも, 欄ごとにすべて保存する.
	 *
	 * @return void
	 */
	public function test_multiple_fields_and_files() {
		$stored = l2duacf7_process_submission(
			$this->make_form(),
			array( 'status' => 'mail_sent' ),
			array(
				'photo-a' => array( $this->make_image( 'a.jpg', 50, 50 ), $this->make_image( 'b.png', 50, 50, 'png' ) ),
				'photo-b' => array( $this->make_image( 'c.jpg', 50, 50 ) ),
				'empty'   => array(),
			),
			false
		);

		$this->assertCount( 2, $stored['photo-a'] );
		$this->assertCount( 1, $stored['photo-b'] );
		$this->assertArrayNotHasKey( 'empty', $stored );
	}

	/**
	 * 1 つのファイルが保存できなくても, ほかのファイルは保存する.
	 *
	 * @return void
	 */
	public function test_failed_file_is_skipped() {
		$stored = l2duacf7_process_submission(
			$this->make_form(),
			array( 'status' => 'mail_sent' ),
			array(
				'photo-a' => array( $this->make_file( 'fake.jpg', 'not an image' ) ),
				'photo-b' => array( $this->make_image( 'ok.jpg', 50, 50 ) ),
			),
			false
		);

		$this->assertArrayNotHasKey( 'photo-a', $stored );
		$this->assertCount( 1, $stored['photo-b'] );
	}

	/**
	 * デモモードのときは保存しない. 結果の demo_mode とフォームの設定のどちらでも.
	 *
	 * @return void
	 */
	public function test_demo_mode() {
		$files = array( 'product-photo' => array( $this->make_image( 'a.jpg', 50, 50 ) ) );

		$this->assertSame(
			array(),
			l2duacf7_process_submission(
				$this->make_form(),
				array(
					'status'    => 'mail_sent',
					'demo_mode' => true,
				),
				$files,
				false
			)
		);
		$this->assertSame( array(), l2duacf7_process_submission( $this->make_form( 'demo_mode: on' ), array( 'status' => 'mail_sent' ), $files, false ) );
	}

	/**
	 * 送信のメタの do_not_store が true なら保存しない.
	 *
	 * @return void
	 */
	public function test_do_not_store() {
		$stored = l2duacf7_process_submission(
			$this->make_form(),
			array( 'status' => 'mail_sent' ),
			array( 'product-photo' => array( $this->make_image( 'a.jpg', 50, 50 ) ) ),
			true
		);

		$this->assertSame( array(), $stored );
	}

	/**
	 * 「その他の設定」の l2d_upload_archive の値ごとの, 止める・止めない.
	 *
	 * @return array[] 設定, 止めるか.
	 */
	public function data_form_setting() {
		return array(
			'off'    => array( 'l2d_upload_archive: off', true ),
			'OFF'    => array( 'l2d_upload_archive: OFF', true ),
			'false'  => array( 'l2d_upload_archive: false', true ),
			'0'      => array( 'l2d_upload_archive:0', true ),
			'on'     => array( 'l2d_upload_archive: on', false ),
			'書かれてない' => array( '', false ),
			'別の設定'   => array( "do_not_store: false\nskip_mail: on", false ),
		);
	}

	/**
	 * 「その他の設定」に l2d_upload_archive: off があるフォームは保存しない.
	 *
	 * @dataProvider data_form_setting
	 *
	 * @param string $setting  「その他の設定」.
	 * @param bool   $disabled 止めるなら true.
	 * @return void
	 */
	public function test_form_setting( $setting, $disabled ) {
		$form = $this->make_form( $setting );

		$this->assertSame( $disabled, l2duacf7_is_disabled_for_form( $form ) );

		$stored = l2duacf7_process_submission(
			$form,
			array( 'status' => 'mail_sent' ),
			array( 'product-photo' => array( $this->make_image( 'a.jpg', 50, 50 ) ) ),
			false
		);
		$this->assertSame( $disabled, array() === $stored );
	}

	/**
	 * ファイルが 1 つも無ければ保存しない(欄が任意で, 付けずに送られたとき).
	 *
	 * @return void
	 */
	public function test_no_files() {
		$this->assertFalse( l2duacf7_should_store( $this->make_form(), array( 'status' => 'mail_sent' ), array( 'product-photo' => array() ), false ) );
		$this->assertFalse( l2duacf7_should_store( $this->make_form(), array( 'status' => 'mail_sent' ), array(), false ) );
	}

	/**
	 * 送信のインスタンスが無いとき(フックが Contact Form 7 の送信の外から呼ばれたとき), 何もしない.
	 *
	 * @return void
	 */
	public function test_on_submit_without_submission() {
		l2duacf7_stored_attachments( array( 'x' => array( 1 ) ) );

		l2duacf7_on_submit( $this->make_form(), array( 'status' => 'mail_sent' ) );

		// 前の値は消え, 何も保存していない.
		$this->assertSame( array(), l2duacf7_stored_attachments() );
	}
}
