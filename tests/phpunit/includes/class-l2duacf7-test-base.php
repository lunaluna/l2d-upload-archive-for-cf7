<?php
/**
 * テストの共通部分.
 *
 * @package L2D_Upload_Archive_For_CF7
 */

/**
 * テスト用のファイルを作る関数と, 後片付けをまとめる.
 */
abstract class L2DUACF7_Test_Base extends WP_UnitTestCase {

	/**
	 * テスト用のファイルを置いたフォルダ. Contact Form 7 の一時フォルダの代わり.
	 *
	 * @var string
	 */
	protected $tmp_dir = '';

	/**
	 * 各テストの前に, テスト用のファイルを置くフォルダを作る.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->tmp_dir = trailingslashit( get_temp_dir() ) . 'l2duacf7-tests-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->tmp_dir );

		// 保存の前の直接のアクセスのチェックで, HTTP のリクエストを出さないよう, 防げている結果を置いておく.
		// チェックそのものは admin.php のテストで確かめる.
		$this->set_protection_status( 'protected' );
	}

	/**
	 * 直接のアクセスのチェックの結果を, 保存してある状態にする.
	 *
	 * @param string $status 'protected', 'exposed', 'unknown' のどれか.
	 * @return void
	 */
	protected function set_protection_status( $status ) {
		set_transient(
			L2DUACF7_PROTECTION_TRANSIENT,
			array(
				'status'  => $status,
				'code'    => 'exposed' === $status ? 200 : 403,
				'message' => '',
			)
		);
	}

	/**
	 * 各テストのあとに, テスト用のファイルと専用フォルダを消す.
	 *
	 * メディアの投稿はテストの仕組みが巻き戻すが, ファイルは残るので, ここで消す.
	 *
	 * @return void
	 */
	public function tear_down() {
		foreach ( array( $this->tmp_dir, l2duacf7_get_base_dir() ) as $dir ) {
			if ( '' !== $dir && is_dir( $dir ) ) {
				$this->rmdir( $dir );
				// rmdir() はファイルしか消さず, 消さないファイルの一覧にある名前も残す.
				// 直下の .htaccess などを消してからフォルダを消す.
				// wp-env のコンテナ(Alpine)の PHP には GLOB_BRACE が無いので, scandir() で探す.
				foreach ( array_diff( (array) scandir( $dir ), array( '.', '..' ) ) as $name ) {
					if ( is_file( $dir . '/' . $name ) ) {
						$this->unlink( $dir . '/' . $name );
					}
				}
				$this->delete_folders( $dir );
			}
		}

		parent::tear_down();
	}

	/**
	 * テスト用の画像を作る.
	 *
	 * @param string $name   ファイル名(送信者が付けた名前の代わり).
	 * @param int    $width  幅.
	 * @param int    $height 高さ.
	 * @param string $type   'jpeg' か 'png'.
	 * @return string 作った画像の絶対パス.
	 */
	protected function make_image( $name, $width, $height, $type = 'jpeg' ) {
		$path  = $this->tmp_dir . '/' . $name;
		$image = imagecreatetruecolor( $width, $height );
		imagefill( $image, 0, 0, imagecolorallocate( $image, 200, 100, 50 ) );

		if ( 'png' === $type ) {
			imagepng( $image, $path );
		} else {
			imagejpeg( $image, $path );
		}

		return $path;
	}

	/**
	 * テスト用の Contact Form 7 のフォームを作って保存する.
	 *
	 * @param string $additional_settings 「その他の設定」の中身.
	 * @return WPCF7_ContactForm 保存したフォーム.
	 */
	protected function make_form( $additional_settings = '' ) {
		$form = WPCF7_ContactForm::get_template( array( 'title' => 'テストのフォーム' ) );
		$form->set_properties(
			array(
				'form'                => '[file product-photo filetypes:jpg|png] [submit]',
				'additional_settings' => $additional_settings,
			)
		);
		$form->save();

		return $form;
	}

	/**
	 * テスト用のファイルを, 中身を指定して作る.
	 *
	 * @param string $name     ファイル名.
	 * @param string $contents 中身.
	 * @return string 作ったファイルの絶対パス.
	 */
	protected function make_file( $name, $contents ) {
		$path = $this->tmp_dir . '/' . $name;
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- テスト用のファイル.

		return $path;
	}
}
