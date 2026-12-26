<?php
/**
 * ZZALGUN Guestbook
 * Designed & Developed by ZZALGUN
 * Copyright (C) 2026 ZZALGUN
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Website: https://www.zzalgun.com/
 * Plugin: https://www.zzalgun.com/projects/guestbook/
 *
 * 글 등록 보안 공통 함수: 입력 검증·정제, 작성 시간 토큰, 접속 식별, 작성 횟수 제한, 중복 검사.
 *
 * 설계 기준: docs/architecture-v0.1.md B.11.2, B.11.3, C.1, C.3, D.1
 *
 * @package ZZALGUN_Guestbook
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 입력 크기 (E-5 초기 기준, STEP 5-C 승인).
define( 'ZZALGUN_GBOOK_MAX_REQUEST_BYTES', 32768 );
define( 'ZZALGUN_GBOOK_NAME_MAX_BYTES', 1024 );
define( 'ZZALGUN_GBOOK_CONTENT_MAX_BYTES', 16384 );
define( 'ZZALGUN_GBOOK_NAME_MAX_CHARS', 30 );
define( 'ZZALGUN_GBOOK_CONTENT_MAX_CHARS', 1000 );

// 작성 시간 토큰 (최소 2초, E-1 최대 7일).
define( 'ZZALGUN_GBOOK_TOKEN_MIN_AGE', 2 );
define( 'ZZALGUN_GBOOK_TOKEN_MAX_AGE', 604800 );

// 작성 횟수 제한 (60초 간격, 1시간 5건, E-8).
define( 'ZZALGUN_GBOOK_RATE_INTERVAL', 60 );
define( 'ZZALGUN_GBOOK_RATE_WINDOW', 3600 );
define( 'ZZALGUN_GBOOK_RATE_MAX', 5 );

// 중복 등록 방지 (최근 20건, 24시간, 다른 이름은 20자 이상일 때만, E-4).
define( 'ZZALGUN_GBOOK_DUP_RECENT', 20 );
define( 'ZZALGUN_GBOOK_DUP_WINDOW', 86400 );
define( 'ZZALGUN_GBOOK_DUP_MIN_CHARS', 20 );

/**
 * 용도별 플러그인 전용 비밀 키를 wp_salt()에서 파생합니다. 화면·로그에 출력하지 않습니다.
 *
 * @param string $purpose 용도 이름.
 * @return string
 */
function zzalgun_gbook_secret_key( $purpose ) {
	return hash_hmac( 'sha256', 'zzalgun-guestbook|' . $purpose, wp_salt() );
}

/**
 * 토큰 서명에 쓰는 사이트 host. 요청 헤더(HTTP_HOST)가 아니라 WordPress 사이트 설정(home)에서 얻습니다.
 *
 * @return string
 */
function zzalgun_gbook_site_host() {
	$host = wp_parse_url( home_url(), PHP_URL_HOST );

	return is_string( $host ) ? strtolower( $host ) : '';
}

/**
 * 작성 시간 토큰 서명값 (C.3.3). 서명에 사이트 host와 대상 글 ID를 넣어 다른 사이트·다른 페이지의 토큰을 거부합니다.
 *
 * @param string|int $issued_at 발급 시각 (UTC Unix timestamp).
 * @param string     $rand      서버 생성 난수 (16자리 16진수).
 * @param int        $post_id   방명록이 있는 글 ID.
 * @return string 64자리 16진수.
 */
function zzalgun_gbook_sign_form_token( $issued_at, $rand, $post_id ) {
	$message = 'zzalgun_gbook_form|v1|' . $issued_at . '|' . $rand . '|' . zzalgun_gbook_site_host() . '|' . (int) $post_id;

	return hash_hmac( 'sha256', $message, zzalgun_gbook_secret_key( 'form-token' ) );
}

/**
 * 새 작성 시간 토큰을 발급합니다. 형식: v1.{issued_at}.{rand}.{sig}
 *
 * @param int $post_id 방명록이 있는 글 ID.
 * @return string
 */
function zzalgun_gbook_create_form_token( $post_id ) {
	try {
		$rand = bin2hex( random_bytes( 8 ) );
	} catch ( Exception $e ) {
		$rand = substr( hash( 'sha256', wp_rand() . '|' . microtime() ), 0, 16 );
	}
	$issued_at = (string) time();

	return 'v1.' . $issued_at . '.' . $rand . '.' . zzalgun_gbook_sign_form_token( $issued_at, $rand, $post_id );
}

/**
 * 작성 시간 토큰을 검증합니다. 서버 시각만 사용합니다.
 *
 * @param mixed $token   제출된 토큰.
 * @param int   $post_id 현재 글 ID.
 * @return string 'ok' | 'invalid' (형식·버전·서명·미래 시각) | 'too_fast' (2초 미만) | 'expired' (7일 초과).
 */
function zzalgun_gbook_check_form_token( $token, $post_id ) {
	if ( ! is_string( $token ) || ! preg_match( '/^v1\.([0-9]{1,12})\.([0-9a-f]{16})\.([0-9a-f]{64})$/', $token, $m ) ) {
		return 'invalid';
	}

	if ( ! hash_equals( zzalgun_gbook_sign_form_token( $m[1], $m[2], $post_id ), $m[3] ) ) {
		return 'invalid';
	}

	$age = time() - (int) $m[1];

	if ( $age < 0 ) {
		return 'invalid';
	}
	if ( $age < ZZALGUN_GBOOK_TOKEN_MIN_AGE ) {
		return 'too_fast';
	}
	if ( $age > ZZALGUN_GBOOK_TOKEN_MAX_AGE ) {
		return 'expired';
	}

	return 'ok';
}

/**
 * 접속 식별값 (E-9). REMOTE_ADDR만 사용하며 프록시 헤더는 읽지 않습니다.
 *
 * IPv4는 주소 전체, IPv6는 /64 단위 (IPv4-mapped IPv6는 IPv4로 취급). 원본 IP 대신 HMAC 앞 32자를 씁니다.
 *
 * @param mixed $remote_addr REMOTE_ADDR 값.
 * @return string 식별값. 없거나 유효하지 않으면 빈 문자열.
 */
function zzalgun_gbook_client_key( $remote_addr ) {
	if ( ! is_string( $remote_addr ) ) {
		return '';
	}

	if ( false !== filter_var( $remote_addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
		$normalized = '4:' . $remote_addr;
	} elseif ( false !== filter_var( $remote_addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
		$binary = inet_pton( $remote_addr );
		if ( false === $binary || 16 !== strlen( $binary ) ) {
			return '';
		}
		if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $binary, 0, 12 ) ) {
			$normalized = '4:' . inet_ntop( substr( $binary, 12 ) );
		} else {
			$normalized = '6:' . bin2hex( substr( $binary, 0, 8 ) );
		}
	} else {
		return '';
	}

	return substr( hash_hmac( 'sha256', $normalized, zzalgun_gbook_secret_key( 'rate-limit' ) ), 0, 32 );
}

/**
 * 작성 횟수 제한 검사 (읽기만 함). 60초 간격과 1시간 최대 건수를 따로 확인합니다.
 *
 * Transient 기반 최선 노력 방식이며 동시 요청을 완벽하게 막지 못합니다 (B.11.2).
 *
 * @param string $key 접속 식별값.
 * @return bool 등록 가능 여부.
 */
function zzalgun_gbook_rate_limit_allows( $key ) {
	$now = time();

	$last = get_transient( 'zzalgun_gbook_rl_i_' . $key );
	if ( is_numeric( $last ) && $now - (int) $last < ZZALGUN_GBOOK_RATE_INTERVAL ) {
		return false;
	}

	$hour = get_transient( 'zzalgun_gbook_rl_h_' . $key );
	if ( is_array( $hour ) && isset( $hour['count'], $hour['start'] )
		&& $now - (int) $hour['start'] < ZZALGUN_GBOOK_RATE_WINDOW
		&& (int) $hour['count'] >= ZZALGUN_GBOOK_RATE_MAX ) {
		return false;
	}

	return true;
}

/**
 * 등록 성공 뒤 작성 횟수를 기록합니다. 1시간 창은 첫 등록 시각을 기준으로 유지하며 연장하지 않습니다.
 *
 * @param string $key 접속 식별값.
 * @return bool 두 기록이 모두 저장되었는지.
 */
function zzalgun_gbook_rate_limit_record( $key ) {
	$now = time();

	$saved = set_transient( 'zzalgun_gbook_rl_i_' . $key, $now, ZZALGUN_GBOOK_RATE_INTERVAL );

	$hour = get_transient( 'zzalgun_gbook_rl_h_' . $key );
	if ( is_array( $hour ) && isset( $hour['count'], $hour['start'] ) && $now - (int) $hour['start'] < ZZALGUN_GBOOK_RATE_WINDOW ) {
		$count = (int) $hour['count'] + 1;
		$start = (int) $hour['start'];
	} else {
		$count = 1;
		$start = $now;
	}

	$ttl   = max( 1, $start + ZZALGUN_GBOOK_RATE_WINDOW - $now );
	$saved = set_transient(
		'zzalgun_gbook_rl_h_' . $key,
		array(
			'count' => $count,
			'start' => $start,
		),
		$ttl
	) && $saved;

	return $saved;
}

/**
 * 이름·내용 한 필드를 검증·정제합니다 (C.1.2의 5~12단계). 자르지 않고 거부합니다.
 *
 * @param string $raw   wp_unslash() 이후 원본.
 * @param string $field 'name' 또는 'content'.
 * @return array array( 정제된 값 또는 null, 오류 코드 또는 null ).
 */
function zzalgun_gbook_prepare_field( $raw, $field ) {
	$is_content = 'content' === $field;
	$max_bytes  = $is_content ? ZZALGUN_GBOOK_CONTENT_MAX_BYTES : ZZALGUN_GBOOK_NAME_MAX_BYTES;
	$max_chars  = $is_content ? ZZALGUN_GBOOK_CONTENT_MAX_CHARS : ZZALGUN_GBOOK_NAME_MAX_CHARS;

	if ( strlen( $raw ) > $max_bytes ) {
		return array( null, 'invalid' );
	}
	if ( '' !== $raw && '' === wp_check_invalid_utf8( $raw ) ) {
		return array( null, 'invalid' );
	}

	$value = str_replace( array( "\r\n", "\r" ), "\n", $raw );

	// 제어 문자 (C.1.3): 내용은 줄바꿈만 보존. C0/C1 제어 문자(\t 포함)와 양방향 제어 문자 제거. ZWJ·변형 선택자는 보존.
	$pattern = $is_content
		? '/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u'
		: '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';
	$value   = preg_replace( $pattern, '', $value );
	if ( null === $value ) {
		return array( null, 'invalid' );
	}

	$value = trim( $is_content ? sanitize_textarea_field( $value ) : sanitize_text_field( $value ) );

	if ( '' === $value ) {
		return array( null, $field . '_empty' );
	}
	if ( mb_strlen( $value, 'UTF-8' ) > $max_chars ) {
		return array( null, $field . '_long' );
	}

	return array( $value, null );
}

/**
 * 중복 비교용 정규화. 비교에만 쓰고 저장값은 바꾸지 않습니다.
 *
 * @param string $text 값.
 * @return string
 */
function zzalgun_gbook_normalize_for_compare( $text ) {
	$text = trim( (string) preg_replace( '/\s+/u', ' ', (string) $text ) );

	if ( class_exists( 'Normalizer' ) ) {
		$nfc = Normalizer::normalize( $text, Normalizer::FORM_C );
		if ( is_string( $nfc ) ) {
			$text = $nfc;
		}
	}

	return mb_strtolower( $text, 'UTF-8' );
}

/**
 * 중복 등록 검사 (C.3.5). 공개·비공개를 포함한 최근 20건 중 24시간 이내 글과 비교합니다. DB 조회 1회.
 *
 * - 같은 이름 + 같은 내용: 차단
 * - 다른 이름 + 같은 내용: 정규화된 내용이 20자 이상일 때만 차단
 *
 * @param string $name    정제된 이름.
 * @param string $content 정제된 내용.
 * @return bool|null 중복이면 true, 아니면 false, DB 오류면 null.
 */
function zzalgun_gbook_is_duplicate( $name, $content ) {
	global $wpdb;

	$table = zzalgun_gbook_table_name();

	// 오류를 화면과 서버 오류 로그 모두에 남기지 않습니다. 일부 DB 드라이버는 오류 로그에
	// 호출 인자(방문자 이름·내용)가 들어간 스택 추적을 남기기 때문입니다 (STEP 5-C 시험에서 확인).
	$suppress = $wpdb->suppress_errors( true );

	// 제3자 코드(필터 등)가 예외를 던져도 이전 오류 억제 상태를 복원합니다. 예외는 삼키지 않고 그대로 전파됩니다.
	try {
		// 테이블 이름은 고정 값이며 사용자 입력이 없습니다. LIMIT은 상수입니다.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT name, content, created_at FROM %i ORDER BY id DESC LIMIT %d', $table, ZZALGUN_GBOOK_DUP_RECENT ), ARRAY_A );

		$db_error = $wpdb->last_error;
	} finally {
		$wpdb->suppress_errors( $suppress );
	}

	if ( '' !== $db_error || ! is_array( $rows ) ) {
		return null;
	}

	$cutoff       = time() - ZZALGUN_GBOOK_DUP_WINDOW;
	$norm_name    = zzalgun_gbook_normalize_for_compare( $name );
	$norm_content = zzalgun_gbook_normalize_for_compare( $content );
	$long_content = mb_strlen( $norm_content, 'UTF-8' ) >= ZZALGUN_GBOOK_DUP_MIN_CHARS;

	foreach ( $rows as $row ) {
		$created = isset( $row['created_at'] ) ? strtotime( $row['created_at'] . ' UTC' ) : false;
		if ( false === $created || $created < $cutoff ) {
			continue;
		}
		if ( zzalgun_gbook_normalize_for_compare( isset( $row['content'] ) ? $row['content'] : '' ) !== $norm_content ) {
			continue;
		}
		if ( $long_content || zzalgun_gbook_normalize_for_compare( isset( $row['name'] ) ? $row['name'] : '' ) === $norm_name ) {
			return true;
		}
	}

	return false;
}
