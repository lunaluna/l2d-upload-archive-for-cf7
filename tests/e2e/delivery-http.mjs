#!/usr/bin/env node
/**
 * 配信(admin-post.php?action=l2duacf7_file)の実際の HTTP の応答を確かめる.
 *
 * PHPUnit は, 渡すファイルを決める関数(l2duacf7_resolve_file_request())の戻り値までしか見られない.
 * ここでは wp-env の開発用サイトに実際にリクエストを送り, ステータス・ヘッダー・本文を確かめる
 * (セキュリティのレビューの指摘 4).
 *
 * 使い方(リポジトリのルートで. wp-env start のあと):
 *
 *     node tests/e2e/delivery-http.mjs
 *
 * 1. tests/e2e/setup.php で, 確認用のメディアと編集者を作る(wp-env run cli).
 * 2. ログインしていない・編集者・管理者で, リクエストを送って確かめる.
 * 3. 終わったら, 作ったものを消す(失敗したときも消す).
 *
 * 依存は無い(Node 18 以降の fetch と標準のモジュールだけ). 失敗が 1 つでもあれば, 終了コードは 1.
 */

import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { basename, resolve } from 'node:path';

// wp-env は, リポジトリのフォルダ名で wp-content/plugins/<名前> に置く.
const PLUGIN_DIR = `wp-content/plugins/${ basename( resolve( '.' ) ) }`;

/**
 * Tests/e2e/setup.php を wp-env の cli コンテナで実行する.
 *
 * @param {string} command 'setup' か 'teardown'.
 * @return {string} 標準出力.
 */
function runSetup( command ) {
	const result = spawnSync(
		'wp-env',
		[ 'run', 'cli', `--env-cwd=${ PLUGIN_DIR }`, 'wp', 'eval-file', 'tests/e2e/setup.php', command ],
		{ encoding: 'utf8' }
	);
	if ( result.status !== 0 ) {
		throw new Error( `setup.php ${ command } に失敗しました:\n${ result.stdout }\n${ result.stderr }` );
	}
	return result.stdout;
}

/**
 * ログインして, Cookie ヘッダーの値を返す.
 *
 * @param {string} home     サイトの URL(末尾に /).
 * @param {Object} user     login と password.
 * @return {Promise<string>} Cookie ヘッダーの値.
 */
async function login( home, user ) {
	const body = new URLSearchParams( {
		log: user.login,
		pwd: user.password,
		'wp-submit': 'Log In',
		testcookie: '1',
	} );
	const response = await fetch( `${ home }wp-login.php`, {
		method: 'POST',
		body,
		redirect: 'manual',
		headers: { Cookie: 'wordpress_test_cookie=WP%20Cookie%20check' },
	} );
	const cookies = response.headers
		.getSetCookie()
		.map( ( c ) => c.split( ';' )[ 0 ] )
		.filter( ( c ) => c.startsWith( 'wordpress_' ) );
	if ( response.status !== 302 || ! cookies.some( ( c ) => c.startsWith( 'wordpress_logged_in_' ) ) ) {
		throw new Error( `${ user.login } でログインできませんでした(ステータス ${ response.status })` );
	}
	return cookies.join( '; ' );
}

/**
 * リクエストを送り, 本文の MD5 も添えて返す.
 *
 * @param {string} url     URL.
 * @param {string} cookie  Cookie ヘッダーの値. ログインしないなら空.
 * @param {string} method  メソッド.
 * @return {Promise<Object>} status, headers, body(文字列), md5, length.
 */
async function request( url, cookie = '', method = 'GET' ) {
	const response = await fetch( url, {
		method,
		redirect: 'manual',
		headers: cookie ? { Cookie: cookie } : {},
	} );
	const buffer = Buffer.from( await response.arrayBuffer() );
	return {
		status: response.status,
		headers: response.headers,
		body: buffer.toString( 'utf8' ),
		md5: createHash( 'md5' ).update( buffer ).digest( 'hex' ),
		length: buffer.length,
	};
}

/**
 * Content-Disposition の filename* を読む.
 *
 * @param {string|null} value ヘッダーの値.
 * @return {Object} type, filename, filenameStar.
 */
function parseDisposition( value ) {
	const header = value ?? '';
	const type = header.split( ';' )[ 0 ].trim();
	const plain = /filename="([^"]*)"/.exec( header );
	const star = /filename\*=UTF-8''([^;]+)/.exec( header );
	return {
		type,
		filename: plain ? plain[ 1 ] : null,
		filenameStar: star ? decodeURIComponent( star[ 1 ] ) : null,
	};
}

const results = [];

/**
 * 1 つの確認の結果を記録する.
 *
 * @param {string}  name 確認の名前.
 * @param {boolean} ok   通ったか.
 * @param {string}  info 補足.
 */
function check( name, ok, info = '' ) {
	results.push( { name, ok, info } );
}

/**
 * PHP の警告などが本文に出ていないか.
 *
 * @param {string} body 本文.
 * @return {boolean} 出ていなければ true.
 */
function noPhpNotice( body ) {
	return ! /(Warning|Notice|Deprecated|Fatal error)<\/b>:|PHP (Warning|Notice|Deprecated)/.test( body );
}

/**
 * ファイルを渡す応答のヘッダーと本文を確かめる.
 *
 * @param {string} name     確認の名前.
 * @param {Object} res      request() の戻り値.
 * @param {Object} expected type, disposition, md5, length, filename.
 */
function checkFileResponse( name, res, expected ) {
	const cacheControl = res.headers.get( 'cache-control' ) ?? '';
	const disposition = parseDisposition( res.headers.get( 'content-disposition' ) );

	check( `${ name }: 200`, res.status === 200, `status=${ res.status }` );
	// PHP は text/* に ;charset=UTF-8 を自動で付ける(default_charset)ので, 前方一致で比べる.
	const contentType = res.headers.get( 'content-type' ) ?? '';
	check( `${ name }: Content-Type`, contentType === expected.type || contentType.startsWith( `${ expected.type };` ), contentType );
	check( `${ name }: Content-Length`, res.headers.get( 'content-length' ) === String( expected.length ), res.headers.get( 'content-length' ) );
	check( `${ name }: nosniff`, res.headers.get( 'x-content-type-options' ) === 'nosniff' );
	check( `${ name }: Cache-Control に no-store と private`, /no-store/.test( cacheControl ) && /private/.test( cacheControl ), cacheControl );
	check( `${ name }: Content-Disposition の種類`, disposition.type === expected.disposition, disposition.type );
	check( `${ name }: filename* が送信者の付けた名前`, disposition.filenameStar === expected.filename, disposition.filenameStar ?? '' );
	// filename(引用符で囲む方)は, 古いブラウザ向けの ASCII だけの名前であること.
	check(
		`${ name }: filename が ASCII だけで引用符を含まない`,
		disposition.filename !== null && /^[\x20-\x7e]*$/.test( disposition.filename ) && ! disposition.filename.includes( '"' ),
		JSON.stringify( disposition.filename )
	);
	// 日本語などを除いた名前には, メディアの ID が付く(重ならないようにするため).
	check( `${ name }: filename が期待どおり`, disposition.filename === expected.asciiFilename, `${ JSON.stringify( disposition.filename ) } / 期待 ${ expected.asciiFilename }` );
	if ( expected.md5 ) {
		check( `${ name }: 本文がファイルと一致`, res.md5 === expected.md5 && res.length === expected.length, `md5=${ res.md5 }` );
	}
}

/**
 * ファイルを渡さない応答(403・404)を確かめる.
 *
 * @param {string} name   確認の名前.
 * @param {Object} res    request() の戻り値.
 * @param {number} status 期待するステータス.
 * @param {Object} data   setup の結果(本文にファイルの中身が出ていないかの確認に使う).
 */
function checkDenied( name, res, status, data ) {
	check( `${ name }: ${ status }`, res.status === status, `status=${ res.status }` );
	check( `${ name }: ファイルの中身を返さない`, ! [ data.image.main.md5, data.image.thumb.md5, data.text.md5 ].includes( res.md5 ) );
	check( `${ name }: PHP の警告が出ていない`, noPhpNotice( res.body ) );
	const cacheControl = res.headers.get( 'cache-control' ) ?? '';
	check( `${ name }: Cache-Control に no-store`, /no-store/.test( cacheControl ), cacheControl );
}

async function main() {
	const output = runSetup( 'setup' );
	const json = output.split( '\n' ).find( ( line ) => line.startsWith( '{' ) );
	if ( ! json ) {
		throw new Error( `setup.php の出力に JSON がありません:\n${ output }` );
	}
	const data = JSON.parse( json );

	try {
		const adminCookie = await login( data.home, data.admin );
		const editorCookie = await login( data.home, data.editor );
		const imageName = data.image.title.replace( /\.jpg$/, '' );
		// 期待値は「元の文字に戻した名前」. 保存された値が実体参照を含むときに, 戻せているかも見る.
		check( '確認用のタイトルに & が入っている', imageName.includes( '"A" & B' ), `${ data.image.title } / 保存値 ${ data.image.stored }` );

		// ログインしていない・編集者: ファイルがあっても 403.
		checkDenied( 'ログインしていない・本体', await request( data.image.main.url ), 403, data );
		checkDenied( 'ログインしていない・サムネイル', await request( data.image.thumb.url ), 403, data );
		checkDenied( '編集者・本体', await request( data.image.main.url, editorCookie ), 403, data );
		checkDenied( 'ログインしていない・無い ID', await request( `${ data.home }wp-admin/admin-post.php?action=l2duacf7_file&id=999999&f=x.jpg` ), 403, data );

		// 管理者: 本体・サイズ別の画像・元の画像・テキスト.
		checkFileResponse( '管理者・本体', await request( data.image.main.url, adminCookie ), {
			type: 'image/jpeg',
			disposition: 'inline',
			md5: data.image.main.md5,
			length: data.image.main.length,
			filename: `${ imageName }.jpg`,
			asciiFilename: `l2duacf7-e2e-A-B-1-${ data.image.id }.jpg`,
		} );
		checkFileResponse( '管理者・サムネイル', await request( data.image.thumb.url, adminCookie ), {
			type: 'image/jpeg',
			disposition: 'inline',
			md5: data.image.thumb.md5,
			length: data.image.thumb.length,
			filename: `${ imageName }${ data.image.thumb.suffix }.jpg`,
			asciiFilename: `l2duacf7-e2e-A-B-1-${ data.image.id }${ data.image.thumb.suffix }.jpg`,
		} );
		checkFileResponse( '管理者・元の画像', await request( data.image.original.url, adminCookie ), {
			type: 'image/jpeg',
			disposition: 'inline',
			md5: data.image.original.md5,
			length: data.image.original.length,
			filename: `${ imageName }.jpg`,
			asciiFilename: `l2duacf7-e2e-A-B-1-${ data.image.id }.jpg`,
		} );
		checkFileResponse( '管理者・テキスト', await request( data.text.url, adminCookie ), {
			type: 'text/plain',
			disposition: 'attachment',
			md5: data.text.md5,
			length: data.text.length,
			filename: '[l2duacf7-e2e] memo.txt',
			// ASCII だけの名前なので, ID は付かない.
			asciiFilename: 'l2duacf7-e2e-memo.txt',
		} );

		// HEAD: ヘッダーは GET と同じで, 本文は無い.
		const head = await request( data.image.main.url, adminCookie, 'HEAD' );
		check( 'HEAD: 200', head.status === 200, `status=${ head.status }` );
		check( 'HEAD: Content-Length', head.headers.get( 'content-length' ) === String( data.image.main.length ), head.headers.get( 'content-length' ) );
		check( 'HEAD: 本文が無い', head.length === 0, `length=${ head.length }` );

		// POST: 読み取りだけなので, クエリ文字列があれば GET と同じに渡す(状態は変えない).
		const post = await request( data.image.main.url, adminCookie, 'POST' );
		check( 'POST(クエリ文字列あり): 200 で同じファイル', post.status === 200 && post.md5 === data.image.main.md5, `status=${ post.status }` );

		// 渡してはいけないもの(管理者でも 404).
		const url = new URL( data.image.main.url );
		const f = url.searchParams.get( 'f' );
		const id = url.searchParams.get( 'id' );
		const base = `${ data.home }wp-admin/admin-post.php?action=l2duacf7_file`;
		const notFound = {
			'一覧に無いファイル名': `${ base }&id=${ id }&f=${ f.replace( /[^/]+$/, 'nothing.jpg' ) }`,
			'さかのぼるパス': `${ base }&id=${ id }&f=../../index.php`,
			'専用フォルダの .htaccess': `${ base }&id=${ id }&f=.htaccess`,
			'ほかのメディアの ID': `${ base }&id=${ data.text.id }&f=${ f }`,
			'f が配列': `${ base }&id=${ id }&f[]=${ f }`,
			'id が配列': `${ base }&id[]=${ id }&f=${ f }`,
			'f が空': `${ base }&id=${ id }&f=`,
		};
		for ( const [ name, target ] of Object.entries( notFound ) ) {
			checkDenied( `管理者・${ name }`, await request( target, adminCookie ), 404, data );
		}

		// 同じ名前のクエリが重なったとき: PHP は後ろの値を使う. 後ろが正しい値なら渡し, 違えば 404.
		const lastGood = await request( `${ base }&id=${ id }&f=nothing.jpg&f=${ f }`, adminCookie );
		check( '重複した f(後ろが正しい): 200', lastGood.status === 200 && lastGood.md5 === data.image.main.md5, `status=${ lastGood.status }` );
		checkDenied( '重複した f(後ろが違う)', await request( `${ base }&id=${ id }&f=${ f }&f=nothing.jpg`, adminCookie ), 404, data );
	} finally {
		runSetup( 'teardown' );
	}

	let failed = 0;
	for ( const r of results ) {
		if ( ! r.ok ) {
			failed++;
		}
		console.log( `${ r.ok ? 'ok  ' : 'FAIL' } ${ r.name }${ r.info && ! r.ok ? `  (${ r.info })` : '' }` );
	}
	console.log( `\n${ results.length - failed } / ${ results.length } 件が通りました.` );
	process.exitCode = failed > 0 ? 1 : 0;
}

main().catch( ( error ) => {
	console.error( error );
	process.exitCode = 1;
} );
