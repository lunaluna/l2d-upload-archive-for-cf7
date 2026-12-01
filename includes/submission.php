<?php
/**
 * フォームの送信のときに, 添付ファイルを保存する.
 *
 * Contact Form 7 の wpcf7_submit に優先度 9 で登録する. 理由は次のとおり.
 *
 * - wpcf7_submit は, メールの送信まで終わったあとに呼ばれる(contact-form.php の submit()).
 *   この時点では, 一時フォルダのファイルはまだ残っている. Contact Form 7 が一時ファイルを消すのは,
 *   送信のインスタンスが破棄されるとき(submission.php の __destruct())で, リクエストの終わりになる.
 * - Contact Form 7 の Flamingo への保存(modules/flamingo.php)は, 同じフックの優先度 10.
 *   それより前に保存しておけば, Flamingo の欄の値をファイルの URL に置き換えられる(flamingo.php).
 * - 確認画面のプラグイン(confirm-plus-contact-form-7)は, 確認画面への送信のときに
 *   remove_all_actions( 'wpcf7_submit' ) をするので, 確認画面の段階では保存されない.
 *   wpcf7_before_send_mail で保存すると, 確認画面と最終送信で 2 回保存されてしまう.
 *
 * @package L2D_Upload_Archive_For_CF7
 */

defined( 'ABSPATH' ) || exit;

/**
 * 添付ファイルを保存する送信の状態.
 *
 * メールの送信に失敗したとき(mail_failed)も, ファイルは残す. 送信者の手元にしか無いファイルなので.
 * スパム(spam)は, Contact Form 7 がファイルを受け取る前に判定するので, 添付が無い.
 */
const L2DUACF7_STORE_STATUSES = array( 'mail_sent', 'mail_failed' );

/**
 * このフォームで, 保存を止める設定になっているかを返す.
 *
 * フォームの「その他の設定」に l2d_upload_archive: off と書くと止まる.
 * off のほか, Contact Form 7 の is_true() の逆にあたる false と 0 も受け付ける.
 * 書かれていないとき, それ以外の値のときは保存する(file タグのある全フォームが対象の既定).
 *
 * @param WPCF7_ContactForm $contact_form フォーム.
 * @return bool 止める設定なら true.
 */
function l2duacf7_is_disabled_for_form( $contact_form ) {
	$value = $contact_form->pref( 'l2d_upload_archive' );

	return in_array( strtolower( trim( (string) $value ) ), array( 'off', 'false', '0' ), true );
}

/**
 * 添付ファイルを保存するかを返す.
 *
 * 状態ごとの扱いは, README の「保存する条件」に表でまとめている.
 *
 * @param WPCF7_ContactForm $contact_form   フォーム.
 * @param array             $result         wpcf7_submit に渡される送信の結果.
 * @param array             $uploaded_files 欄の名前 => ファイルの絶対パスの配列.
 * @param bool              $do_not_store   送信のメタの do_not_store. 「その他の設定」の
 *                                          do_not_store: true のほか, consent_for:storage の
 *                                          チェックが無いときにも true になる(submission.php).
 * @return bool 保存するなら true.
 */
function l2duacf7_should_store( $contact_form, $result, $uploaded_files, $do_not_store ) {
	if ( empty( $result['status'] ) || ! in_array( $result['status'], L2DUACF7_STORE_STATUSES, true ) ) {
		return false;
	}

	// デモモードではメールも送らず Flamingo にも保存しないので, ファイルも保存しない.
	if ( ! empty( $result['demo_mode'] ) || $contact_form->in_demo_mode() ) {
		return false;
	}

	// 保存しないでほしいという送信者・運用者の意思なので, Flamingo と同じく従う.
	if ( $do_not_store ) {
		return false;
	}

	if ( l2duacf7_is_disabled_for_form( $contact_form ) ) {
		return false;
	}

	// 欄はあっても, ファイルを付けずに送られることがある(任意の欄).
	foreach ( (array) $uploaded_files as $paths ) {
		if ( ! empty( $paths ) ) {
			return true;
		}
	}

	return false;
}

/**
 * 条件を満たせば添付ファイルを保存し, 欄ごとのメディアの ID を返す.
 *
 * 1 つのファイルの保存に失敗しても, 送信そのものは止めない. error_log に書いて, 次のファイルへ進む.
 * 保存できなかったファイルは結果に入らないので, Flamingo の欄はハッシュ値のまま残る.
 *
 * @param WPCF7_ContactForm $contact_form   フォーム.
 * @param array             $result         wpcf7_submit に渡される送信の結果.
 * @param array             $uploaded_files 欄の名前 => ファイルの絶対パスの配列.
 * @param bool              $do_not_store   送信のメタの do_not_store.
 * @return array<string, int[]> 欄の名前 => メディアの ID の配列. 保存しないときは空.
 */
function l2duacf7_process_submission( $contact_form, $result, $uploaded_files, $do_not_store ) {
	if ( ! l2duacf7_should_store( $contact_form, $result, $uploaded_files, $do_not_store ) ) {
		return array();
	}

	$stored = array();

	foreach ( (array) $uploaded_files as $field => $paths ) {
		foreach ( (array) $paths as $path ) {
			$attachment_id = l2duacf7_store_file(
				$path,
				array(
					'form_title'    => $contact_form->title(),
					'form_id'       => $contact_form->id(),
					'original_name' => l2duacf7_upload_names()[ wp_basename( $path ) ] ?? '',
				)
			);

			if ( is_wp_error( $attachment_id ) ) {
				l2duacf7_log( sprintf( 'フォーム %d の欄 %s のファイルを保存できませんでした: %s', $contact_form->id(), $field, $attachment_id->get_error_message() ) );
				continue;
			}

			$stored[ $field ][] = $attachment_id;
		}
	}

	return $stored;
}

/**
 * 一時フォルダでのファイル名 => 送信者が付けた名前 の対応を, このリクエストの間だけ持っておく.
 *
 * @param string|null $stored_name   一時フォルダでのファイル名. null なら読むだけ.
 * @param string      $original_name 送信者が付けた名前.
 * @return array<string, string> 一時フォルダでのファイル名 => 送信者が付けた名前.
 */
function l2duacf7_upload_names( $stored_name = null, $original_name = '' ) {
	static $names = array();

	if ( null !== $stored_name ) {
		$names[ $stored_name ] = $original_name;
	}

	return $names;
}

/**
 * Contact Form 7 が一時フォルダに移す前のファイル名を覚えておく.
 *
 * Contact Form 7 は, 一時フォルダに移すときに wp_unique_filename() を通し, その中で
 * sanitize_file_name() が呼ばれる. WP Multibyte Patch が有効だと, このフィルターで日本語を含む名前が
 * MD5(例: e9f0ad2cd0e86b8ea98b4a9ed2361a61.jpg)に変わり, 元の名前が分からなくなる
 * (2026-12-01 に運用先の E2E で見つけた. CF7 6.2.4.1 の includes/file.php, WP Multibyte Patch の
 * sanitize_file_name()).
 *
 * wpcf7_upload_file_name は sanitize_file_name() の前に呼ばれ, CF7 が危険な文字を除いたあとの
 * 名前を受け取る. ここで sanitize_file_name() を通したあとの名前を計算し, 対応を覚えておく.
 * 一時フォルダは送信ごとにランダムなので, 同じ名前のファイルがほかにあって -1 が付くことは,
 * 同じ欄に同じ名前の複数のファイルを付けたときだけ. そのときは, 対応が見つからず一時フォルダの名前のままになる.
 *
 * @param string $filename CF7 が危険な文字を除いたあとの名前.
 * @return string 変えずに返す.
 */
function l2duacf7_remember_upload_name( $filename ) {
	l2duacf7_upload_names( sanitize_file_name( $filename ), (string) $filename );

	return $filename;
}
// ほかのプラグインが名前を変えたあとの値を覚えるため, 遅い優先度にする.
add_filter( 'wpcf7_upload_file_name', 'l2duacf7_remember_upload_name', 99 );

/**
 * このリクエストで保存したメディアの ID を, 欄ごとに持っておく.
 *
 * 保存(優先度 9)と, Flamingo への保存のフィルター(優先度 10 の中で呼ばれる)は
 * 同じリクエストの中なので, 関数の static で受け渡す. DB には残さない.
 *
 * @param array<string, int[]>|null $stored 置き換える値. null なら読むだけ.
 * @return array<string, int[]> 欄の名前 => メディアの ID の配列.
 */
function l2duacf7_stored_attachments( $stored = null ) {
	static $current = array();

	if ( null !== $stored ) {
		$current = $stored;
	}

	return $current;
}

/**
 * Wpcf7_submit のフックの入口.
 *
 * 送信のインスタンスから添付ファイルと do_not_store を取り出して, 保存を任せる.
 *
 * @param WPCF7_ContactForm $contact_form フォーム.
 * @param array             $result       送信の結果.
 * @return void
 */
function l2duacf7_on_submit( $contact_form, $result ) {
	// 前の送信の結果が残らないよう, 先に空にする(1 リクエストで送信は 1 回だが, 念のため).
	l2duacf7_stored_attachments( array() );

	if ( ! class_exists( 'WPCF7_Submission' ) ) {
		return;
	}

	$submission = WPCF7_Submission::get_instance();
	if ( ! $submission ) {
		return;
	}

	l2duacf7_stored_attachments(
		l2duacf7_process_submission(
			$contact_form,
			(array) $result,
			(array) $submission->uploaded_files(),
			(bool) $submission->get_meta( 'do_not_store' )
		)
	);
}
add_action( 'wpcf7_submit', 'l2duacf7_on_submit', 9, 2 );

/**
 * エラーを PHP のエラーログに書く.
 *
 * 送信者には見せず, 送信そのものも止めない. 管理者がサーバーのログで気づけるようにする.
 *
 * @param string $message メッセージ.
 * @return void
 */
function l2duacf7_log( $message ) {
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- 送信を止めずに失敗を残すため, 意図して使う.
	error_log( '[L2D Upload Archive for CF7] ' . $message );
}
