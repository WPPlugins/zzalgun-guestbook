<?php
/**
 * ZZALGUN Guestbook
 * Designed & Developed by ZZALGUN
 * Copyright (C) 2026 ZZALGUN
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Website: https://www.zzalgun.com/
 * Plugin: https://www.zzalgun.com/projects/guestbook/
 *
 * 비회원 글 등록 처리: 같은 페이지 POST → template_redirect에서 검증·저장 → 성공 시 PRG.
 *
 * 설계 기준: docs/architecture-v0.1.md B.11.1, B.11.2, C.1.2, C.3.1, C.4
 *
 * @package ZZALGUN_Guestbook
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 등록 액션 필드 값 (플러그인 전용 고정 문자열).
 */
define( 'ZZALGUN_GBOOK_ACTION_SUBMIT', 'zzalgun_gbook_submit' );

/**
 * 등록 폼의 WordPress nonce 필드 이름 (v1.1.1).
 */
define( 'ZZALGUN_GBOOK_NONCE_FIELD', 'zzalgun_gbook_nonce' );

/**
 * 등록 폼 nonce의 동작 이름. 폼이 있는 공개 Page의 ID에 묶습니다 (v1.1.1).
 *
 * WordPress nonce는 로그인 사용자에게는 그 사용자의 로그인 세션에 묶이지만, 비로그인 방문자는 모두 사용자 ID 0이므로
 * 같은 시간대에는 같은 값을 받습니다. 따라서 nonce는 방문자별 CSRF·재전송 방지나 인증 수단이 아니며,
 * 서명된 작성 시간 토큰과 스팸 방지 검사를 대신하지 않습니다. 유효 시간은 사이트의 nonce_life(기본 1일, 실제 12~24시간)를 따릅니다.
 *
 * @param int $post_id 방명록 Page ID.
 * @return string
 */
function zzalgun_gbook_submit_nonce_action( $post_id ) {
	return 'zzalgun_gbook_submit_' . (int) $post_id;
}

/**
 * PRG 뒤 등록 결과 안내용 GET 파라미터 이름과 유효 시간(초) (v1.1.0).
 */
define( 'ZZALGUN_GBOOK_POSTED_PARAM', 'zzalgun_gbook_posted' );
define( 'ZZALGUN_GBOOK_POSTED_MAX_AGE', 600 );

/**
 * 요청 단위 등록 결과. 세션·쿠키·DB를 쓰지 않고 같은 요청의 숏코드 출력에만 전달합니다.
 *
 * @param array|null $new 새 상태 (null이면 읽기만).
 * @return array {
 *     @type string $status   '' | 'error' | 'success'
 *     @type array  $codes    오류 코드 목록 (내부용)
 *     @type array  $messages 화면 안내 문구
 *     @type array  $invalid  array( 'name' => bool, 'content' => bool )
 *     @type array  $values   다시 보여 줄 원본 입력 (안전한 경우만)
 * }
 */
function zzalgun_gbook_submission_state( $new = null ) {
	static $state = null;

	if ( null !== $new ) {
		$state = $new;
	}

	if ( null === $state ) {
		$state = array(
			'status'   => '',
			'codes'    => array(),
			'messages' => array(),
			'invalid'  => array(
				'name'    => false,
				'content' => false,
			),
			'values'   => array(
				'name'    => '',
				'content' => '',
			),
		);
	}

	return $state;
}

/**
 * 방명록 본체(목록·등록)를 지원하는 현재 Page를 돌려줍니다 (GBOOK-33: Page 전용).
 *
 * 일반 Page(post_type page) 단일 화면이고, 공개 상태이며, 비밀번호 보호가 아니고, 본문(post_content)에 숏코드가 있어야 합니다.
 * 게시글(Post)·사용자 정의 게시글·아카이브는 대상이 아니며, 템플릿·위젯에만 있는 숏코드도 대상이 아닙니다.
 * 등록 처리(zzalgun_gbook_handle_submission)도 이 함수로 대상을 검증하므로, 허용되지 않은 글로 보낸 POST는 처리하지 않습니다.
 *
 * @return WP_Post|null
 */
function zzalgun_gbook_get_submission_post() {
	if ( ! is_singular( 'page' ) ) {
		return null;
	}

	$post = get_queried_object();

	if ( ! ( $post instanceof WP_Post ) || 'page' !== $post->post_type || 'publish' !== get_post_status( $post ) || post_password_required( $post ) ) {
		return null;
	}

	return has_shortcode( $post->post_content, 'zzalgun_guestbook' ) ? $post : null;
}

/**
 * 오류 코드별 안내 문구. 스팸 차단의 구체적인 사유는 드러내지 않습니다.
 *
 * @param string $code 오류 코드.
 * @return string
 */
function zzalgun_gbook_submission_message( $code ) {
	switch ( $code ) {
		case 'name_empty':
			return __( 'Please enter your name.', 'zzalgun-guestbook' );
		case 'name_long':
			return __( 'Your name must be 30 characters or fewer.', 'zzalgun-guestbook' );
		case 'content_empty':
			return __( 'Please enter a message.', 'zzalgun-guestbook' );
		case 'content_long':
			return __( 'Your message must be 1,000 characters or fewer.', 'zzalgun-guestbook' );
		case 'invalid':
		case 'request':
			return __( 'Your message could not be posted because the input was not valid.', 'zzalgun-guestbook' );
		case 'expired':
			return __( 'This form has expired. Please submit it again.', 'zzalgun-guestbook' );
		case 'db':
			return __( 'Your message could not be saved due to a temporary problem. Please try again later.', 'zzalgun-guestbook' );
		case 'turnstile':
			return __( 'The security check could not be completed. Please complete the check again and submit your message.', 'zzalgun-guestbook' );
		case 'spam':
		default:
			return __( 'Your message could not be posted. Please try again later.', 'zzalgun-guestbook' );
	}
}

/**
 * 실패 상태를 기록합니다 (리다이렉트하지 않고 같은 요청에서 표시).
 *
 * @param array $codes   오류 코드 목록.
 * @param array $values  다시 보여 줄 값.
 * @param array $invalid 필드별 오류 표시.
 * @return void
 */
function zzalgun_gbook_submission_fail( $codes, $values, $invalid = array() ) {
	$messages = array();
	foreach ( $codes as $code ) {
		$messages[] = zzalgun_gbook_submission_message( $code );
	}

	zzalgun_gbook_submission_state(
		array(
			'status'   => 'error',
			'codes'    => $codes,
			'messages' => array_values( array_unique( $messages ) ),
			'invalid'  => array_merge(
				array(
					'name'    => false,
					'content' => false,
				),
				$invalid
			),
			'values'   => $values,
		)
	);
}

/**
 * 게시 방식 (v1.1.0). 'approval'(관리자 승인 후 게시)과 정확히 같을 때만 승인 모드이며, 없거나 다른 값은 'immediate'입니다.
 *
 * @return string 'immediate' | 'approval'
 */
function zzalgun_gbook_get_publish_mode() {
	$settings = get_option( ZZALGUN_GBOOK_SETTINGS_OPTION, array() );

	return ( is_array( $settings ) && isset( $settings['publish_mode'] ) && 'approval' === $settings['publish_mode'] ) ? 'approval' : 'immediate';
}

/**
 * 등록 결과 안내용 서명 값의 서명 부분 (PRG 뒤 1회성 안내, 세션·쿠키 없음).
 *
 * @param int    $id      저장된 글 ID.
 * @param int    $time    저장 시각 (Unix).
 * @param string $kind    'p'(즉시 공개) 또는 'a'(승인 대기).
 * @param int    $post_id 방명록 Page ID.
 * @return string 32자리 16진수.
 */
function zzalgun_gbook_sign_posted_notice( $id, $time, $kind, $post_id ) {
	return substr( hash_hmac( 'sha256', (int) $id . '|' . (int) $time . '|' . $kind . '|' . (int) $post_id, zzalgun_gbook_secret_key( 'posted-notice' ) ), 0, 32 );
}

/**
 * PRG 주소에 붙일 등록 결과 값: "{id}.{시각}.{p|a}.{서명}". 이름·내용 등 개인정보는 넣지 않습니다.
 *
 * @param int    $id      저장된 글 ID.
 * @param string $kind    'p' 또는 'a'.
 * @param int    $post_id 방명록 Page ID.
 * @return string
 */
function zzalgun_gbook_create_posted_notice( $id, $kind, $post_id ) {
	$time = time();

	return (int) $id . '.' . $time . '.' . $kind . '.' . zzalgun_gbook_sign_posted_notice( $id, $time, $kind, $post_id );
}

/**
 * PRG 뒤 GET 요청의 등록 결과 안내를 판정합니다.
 *
 * 주소 값만으로 성공을 표시하지 않습니다: 서명(이 Page 전용)·유효 시간(10분)을 확인한 뒤,
 * 그 글이 실제로 DB에 있고 상태가 안내 내용과 맞을 때만 안내합니다. 조건에 맞지 않으면 아무것도 표시하지 않습니다.
 *
 * @param int $post_id 현재 방명록 Page ID.
 * @return string '' | 'published' | 'pending'
 */
function zzalgun_gbook_posted_notice_kind( $post_id ) {
	global $wpdb;

	static $cache = array();
	if ( isset( $cache[ $post_id ] ) ) {
		return $cache[ $post_id ];
	}
	$cache[ $post_id ] = '';

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 읽기 전용 안내 값이며 아래에서 서명·형식을 검증합니다.
	if ( ! isset( $_GET[ ZZALGUN_GBOOK_POSTED_PARAM ] ) || ! is_string( $_GET[ ZZALGUN_GBOOK_POSTED_PARAM ] ) ) {
		return '';
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 아래 정규식으로 검증합니다.
	$raw = wp_unslash( $_GET[ ZZALGUN_GBOOK_POSTED_PARAM ] );
	if ( ! preg_match( '/\A([1-9][0-9]{0,17})\.([0-9]{10})\.([pa])\.([0-9a-f]{32})\z/', $raw, $m ) ) {
		return '';
	}

	$id   = (int) $m[1];
	$time = (int) $m[2];
	$kind = $m[3];
	$age  = time() - $time;
	if ( $age < -60 || $age > ZZALGUN_GBOOK_POSTED_MAX_AGE || ! hash_equals( zzalgun_gbook_sign_posted_notice( $id, $time, $kind, $post_id ), $m[4] ) ) {
		return '';
	}

	$suppress = $wpdb->suppress_errors( true );
	try {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- 기본 키 1건 조회.
		$status   = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', zzalgun_gbook_table_name(), $id ) );
		$db_error = $wpdb->last_error;
	} finally {
		$wpdb->suppress_errors( $suppress );
	}

	if ( '' !== $db_error || null === $status ) {
		return '';
	}

	if ( '1' === (string) $status ) {
		$cache[ $post_id ] = 'published';
	} elseif ( '0' === (string) $status && 'a' === $kind ) {
		$cache[ $post_id ] = 'pending';
	}

	return $cache[ $post_id ];
}

/**
 * 등록 결과 안내 문구.
 *
 * @param string $kind 'published' | 'pending'.
 * @return string
 */
function zzalgun_gbook_posted_message( $kind ) {
	if ( 'pending' === $kind ) {
		return __( 'Your message has been received. It will be shown after an administrator reviews it.', 'zzalgun-guestbook' );
	}

	return __( 'Your message has been posted.', 'zzalgun-guestbook' );
}

/**
 * 글 한 건을 저장합니다. created_at = UTC.
 *
 * 저장 쿼리에는 방문자 입력이 들어 있으므로 실패해도 DB 오류를 화면·오류 로그에 남기지 않습니다 (suppress_errors).
 *
 * @param string $name    정제된 이름.
 * @param string $content 정제된 내용.
 * @param int    $status  1(공개) 또는 0(비공개·승인 대기). 서버가 게시 방식으로 정합니다.
 * @return int 저장된 글 ID. 실패하면 0.
 */
function zzalgun_gbook_insert_entry( $name, $content, $status = 1 ) {
	global $wpdb;

	$suppress = $wpdb->suppress_errors( true );

	// 제3자 코드(필터 등)가 예외를 던져도 이전 오류 억제 상태를 복원합니다. 예외는 삼키지 않고 그대로 전파됩니다.
	try {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- 전용 테이블 저장.
		$result = $wpdb->insert(
			zzalgun_gbook_table_name(),
			array(
				'name'       => $name,
				'content'    => $content,
				'status'     => 1 === $status ? 1 : 0,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%d', '%s' )
		);

		$db_error = $wpdb->last_error;
		$id       = (int) $wpdb->insert_id;
	} finally {
		$wpdb->suppress_errors( $suppress );
	}

	return ( 1 === $result && '' === $db_error && $id > 0 ) ? $id : 0;
}

/**
 * 등록 처리 (template_redirect).
 *
 * 다음을 모두 만족할 때만 처리하고, 그 밖의 요청은 건드리지 않습니다.
 * POST 메서드, 등록 액션 값 일치, 등록 가능한 현재 글 (zzalgun_gbook_get_submission_post).
 *
 * 검사 순서 (C.3.1): 요청 크기·형식 → WordPress nonce 확인 → Honeypot → nonce 결과 → 작성 시간 토큰 →
 * 작성 횟수(읽기) → 입력 정제·길이 → 중복(DB 읽기 1회) → 저장 → 작성 횟수 기록 → PRG.
 * 저장과 작성 횟수 기록 전의 모든 실패는 DB·transient를 바꾸지 않습니다.
 *
 * @return void
 */
function zzalgun_gbook_handle_submission() {
	$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
	if ( 'POST' !== $method ) {
		return;
	}

	if ( ! isset( $_POST['zzalgun_gbook_action'] ) || ! is_string( $_POST['zzalgun_gbook_action'] ) || ZZALGUN_GBOOK_ACTION_SUBMIT !== $_POST['zzalgun_gbook_action'] ) {
		return;
	}

	$post = zzalgun_gbook_get_submission_post();
	if ( null === $post ) {
		return;
	}

	// 이 요청은 방명록 등록 요청입니다. 결과 화면(입력값 포함)이 캐시되지 않도록 합니다.
	nocache_headers();

	$empty_values = array(
		'name'    => '',
		'content' => '',
	);

	// 1. 요청 전체 크기: CONTENT_LENGTH가 숫자이고 상한 이하일 때만 처리합니다.
	$length = isset( $_SERVER['CONTENT_LENGTH'] ) && is_string( $_SERVER['CONTENT_LENGTH'] ) ? sanitize_text_field( wp_unslash( $_SERVER['CONTENT_LENGTH'] ) ) : null;
	if ( ! is_string( $length ) || ! preg_match( '/^[0-9]{1,10}$/', $length ) || (int) $length > ZZALGUN_GBOOK_MAX_REQUEST_BYTES ) {
		zzalgun_gbook_submission_fail( array( 'request' ), $empty_values );
		return;
	}

	// 2. 필수 필드가 모두 있고 문자열인지 (배열 입력 거부).
	foreach ( array( 'zzalgun_gbook_name', 'zzalgun_gbook_content', 'zzalgun_gbook_trap', 'zzalgun_gbook_form_token' ) as $field ) {
		if ( ! isset( $_POST[ $field ] ) || ! is_string( $_POST[ $field ] ) ) {
			zzalgun_gbook_submission_fail( array( 'request' ), $empty_values );
			return;
		}
	}

	// 3. WordPress nonce (v1.1.1): 이 Page에 묶인 등록 nonce를 입력값을 읽기 전에 확인합니다. 결과는 Honeypot 다음에 적용합니다.
	// 없거나 문자열이 아니거나(배열 등) 위조·만료·다른 Page의 값이면 실패입니다. 사이트의 nonce 유효 시간을 바꾸지 않습니다.
	$nonce    = isset( $_POST[ ZZALGUN_GBOOK_NONCE_FIELD ] ) && is_string( $_POST[ ZZALGUN_GBOOK_NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ ZZALGUN_GBOOK_NONCE_FIELD ] ) ) : '';
	$nonce_ok = '' !== $nonce && false !== wp_verify_nonce( $nonce, zzalgun_gbook_submit_nonce_action( $post->ID ) );

	// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 아래 zzalgun_gbook_prepare_field()에서 검증·정제합니다.
	$raw_name    = isset( $_POST['zzalgun_gbook_name'] ) ? wp_unslash( $_POST['zzalgun_gbook_name'] ) : '';
	$raw_content = isset( $_POST['zzalgun_gbook_content'] ) ? wp_unslash( $_POST['zzalgun_gbook_content'] ) : '';
	$trap        = isset( $_POST['zzalgun_gbook_trap'] ) ? wp_unslash( $_POST['zzalgun_gbook_trap'] ) : '';
	$token       = isset( $_POST['zzalgun_gbook_form_token'] ) ? wp_unslash( $_POST['zzalgun_gbook_form_token'] ) : '';
	// 선택형 Turnstile 응답 토큰: 불투명한 값이므로 바꾸지 않고 zzalgun_gbook_turnstile_verify()에서 형식을 검증합니다.
	$turnstile_token = isset( $_POST[ ZZALGUN_GBOOK_TURNSTILE_RESPONSE_FIELD ] ) ? wp_unslash( $_POST[ ZZALGUN_GBOOK_TURNSTILE_RESPONSE_FIELD ] ) : null;
	// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

	// 실패 시 다시 보여 줄 원본: 바이트 상한 이하이고 유효한 UTF-8인 값만 (출력 시 이스케이프).
	$values = array(
		'name'    => ( strlen( $raw_name ) <= ZZALGUN_GBOOK_NAME_MAX_BYTES && ( '' === $raw_name || '' !== wp_check_invalid_utf8( $raw_name ) ) ) ? $raw_name : '',
		'content' => ( strlen( $raw_content ) <= ZZALGUN_GBOOK_CONTENT_MAX_BYTES && ( '' === $raw_content || '' !== wp_check_invalid_utf8( $raw_content ) ) ) ? $raw_content : '',
	);

	// 4. Honeypot.
	if ( '' !== $trap ) {
		zzalgun_gbook_submission_fail( array( 'spam' ), $values );
		return;
	}

	// 5. nonce 결과: 실패하면 저장·작성 횟수 기록 없이 "양식 만료" 안내와 새 nonce·새 토큰이 든 양식을 입력값과 함께 다시 보여 줍니다.
	if ( ! $nonce_ok ) {
		zzalgun_gbook_submission_fail( array( 'expired' ), $values );
		return;
	}

	// 6. 작성 시간 토큰 (서명·대상 글·2초·7일). 실제 양식 유효 시간은 이 7일과 위 nonce 유효 시간 중 짧은 쪽입니다.
	$token_status = zzalgun_gbook_check_form_token( $token, $post->ID );
	if ( 'expired' === $token_status ) {
		zzalgun_gbook_submission_fail( array( 'expired' ), $values );
		return;
	}
	if ( 'ok' !== $token_status ) {
		zzalgun_gbook_submission_fail( array( 'spam' ), $values );
		return;
	}

	// 7. 작성 횟수 제한 (읽기만). REMOTE_ADDR가 없거나 잘못되면 거부합니다.
	$client = zzalgun_gbook_client_key( isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : null );
	if ( '' === $client || ! zzalgun_gbook_rate_limit_allows( $client ) ) {
		zzalgun_gbook_submission_fail( array( 'spam' ), $values );
		return;
	}

	// 8. 입력 정제·길이 (자르지 않고 거부).
	list( $name, $name_error )       = zzalgun_gbook_prepare_field( $raw_name, 'name' );
	list( $content, $content_error ) = zzalgun_gbook_prepare_field( $raw_content, 'content' );
	if ( null !== $name_error || null !== $content_error ) {
		zzalgun_gbook_submission_fail(
			array_values( array_filter( array( $name_error, $content_error ) ) ),
			$values,
			array(
				'name'    => null !== $name_error,
				'content' => null !== $content_error,
			)
		);
		return;
	}

	// 9. 중복 등록 (DB 읽기 1회). DB 오류는 저장하지 않고 일반 안내.
	$duplicate = zzalgun_gbook_is_duplicate( $name, $content );
	if ( null === $duplicate ) {
		zzalgun_gbook_submission_fail( array( 'db' ), $values );
		return;
	}
	if ( true === $duplicate ) {
		zzalgun_gbook_submission_fail( array( 'spam' ), $values );
		return;
	}

	// 9-1. 선택형 Cloudflare Turnstile (GBOOK-35): 켜져 있으면 가벼운 로컬 검사를 모두 통과한 뒤 저장 전에 서버에서 검증합니다.
	// 검증 실패·네트워크 오류·설정 오류는 모두 저장하지 않으며, 다시 표시되는 양식에서 새 토큰으로 재시도할 수 있습니다.
	if ( zzalgun_gbook_turnstile_is_enabled() ) {
		if ( 'ok' !== zzalgun_gbook_turnstile_verify( $turnstile_token ) ) {
			zzalgun_gbook_submission_fail( array( 'turnstile' ), $values );
			return;
		}
	}

	// 10. 저장. 상태는 방문자 입력이 아니라 서버의 게시 방식 설정으로만 정합니다 (즉시 게시 1, 승인 후 게시 0).
	$status = 'approval' === zzalgun_gbook_get_publish_mode() ? 0 : 1;
	$id     = zzalgun_gbook_insert_entry( $name, $content, $status );
	if ( $id < 1 ) {
		zzalgun_gbook_submission_fail( array( 'db' ), $values );
		return;
	}

	// 11. 작성 횟수 기록 (저장 성공 뒤에만). 기록에 실패해도 이미 저장된 글이므로 성공으로 처리합니다.
	zzalgun_gbook_rate_limit_record( $client );

	// 새 글이 공개된 경우에만 방명록·최근 방명록 화면의 페이지 캐시를 비웁니다 (GBOOK-40). 승인 대기 글은 공개 화면에 없으므로 비우지 않습니다.
	if ( 1 === $status ) {
		zzalgun_gbook_clean_page_caches();
	}

	// 12. PRG: 현재 글의 고유주소(1페이지)로 이동합니다. 서명된 결과 값만 붙이며, 이동한 화면에서 DB로 다시 확인합니다.
	$kind = 1 === $status ? 'published' : 'pending';
	zzalgun_gbook_submission_state(
		array(
			'status'   => 'success',
			'codes'    => array(),
			'messages' => array( zzalgun_gbook_posted_message( $kind ) ),
			'invalid'  => array(
				'name'    => false,
				'content' => false,
			),
			'values'   => $empty_values,
		)
	);

	$url = get_permalink( $post );
	if ( is_string( $url ) && '' !== $url ) {
		$url = add_query_arg( ZZALGUN_GBOOK_POSTED_PARAM, zzalgun_gbook_create_posted_notice( $id, 1 === $status ? 'p' : 'a', $post->ID ), $url );
	}
	if ( is_string( $url ) && '' !== $url && ! headers_sent() && wp_safe_redirect( $url, 303 ) ) {
		exit;
	}
	// 리다이렉트할 수 없으면(헤더 출력 이후 등) 같은 요청에서 성공 안내를 보여 줍니다.
}
