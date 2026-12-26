<?php
/**
 * ZZALGUN Guestbook
 * Designed & Developed by ZZALGUN
 * Copyright (C) 2026 ZZALGUN
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Website: https://www.zzalgun.com/
 * Plugin: https://www.zzalgun.com/projects/guestbook/
 *
 * 선택형 Cloudflare Turnstile (Managed) 연동 (GBOOK-35). 기본 꺼짐.
 *
 * - 관리자가 켜고 Site Key·Secret Key를 모두 저장했을 때만 동작합니다.
 * - 공식 스크립트는 방명록 본체가 있는 공개 Page 요청에서만 불러옵니다. 꺼져 있으면 외부 요청이 없습니다.
 * - 서버 검증은 WordPress HTTP API로 공식 Siteverify 엔드포인트에 secret·response만 보냅니다(remoteip 미전송).
 * - success가 정확히 true이고 hostname(사이트 설정의 도메인)·action이 일치할 때만 통과합니다.
 *   네트워크 오류·시간 초과·비정상 응답·형식 오류·설정 오류는 모두 등록을 막습니다(실패 시 건너뛰기 없음).
 * - Secret Key, 토큰, 원시 응답은 화면·로그·오류 메시지에 출력하지 않습니다.
 *
 * @package ZZALGUN_Guestbook
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Cloudflare Turnstile(문서화된 외부 서비스, 선택 기능·기본 꺼짐, readme External services 고지)의 공식 스크립트입니다.
// Cloudflare는 api.js를 이 주소에서 직접 불러오도록 요구하며 복사·프록시를 지원하지 않습니다. 켜져 있고 방명록 Page일 때만 불러옵니다.
// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Required official Turnstile script of a documented, opt-in service (guideline 8).
define( 'ZZALGUN_GBOOK_TURNSTILE_SCRIPT', 'https://challenges.cloudflare.com/turnstile/v0/api.js' );
// 서버 측 검증 API(리소스를 불러오지 않음). 켜져 있을 때 등록 요청에서만 호출합니다.
// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Server-side Siteverify API endpoint, not a loaded resource.
define( 'ZZALGUN_GBOOK_TURNSTILE_VERIFY_URL', 'https://challenges.cloudflare.com/turnstile/v0/siteverify' );
// 방명록 등록 전용 action (영문·숫자·_·- 32자 이내).
define( 'ZZALGUN_GBOOK_TURNSTILE_ACTION', 'zzalgun_gbook_submit' );
// Cloudflare가 정한 응답 토큰 최대 길이.
define( 'ZZALGUN_GBOOK_TURNSTILE_TOKEN_MAX', 2048 );
define( 'ZZALGUN_GBOOK_TURNSTILE_RESPONSE_FIELD', 'cf-turnstile-response' );
// 아래 세 주소는 관리자·처리방침 안내의 일반 링크입니다(리소스를 불러오지 않음).
// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Link to the Cloudflare Privacy Policy page, not a loaded resource.
define( 'ZZALGUN_GBOOK_TURNSTILE_PRIVACY_URL', 'https://www.cloudflare.com/privacypolicy/' );
// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Link to the Cloudflare Website Terms page, not a loaded resource.
define( 'ZZALGUN_GBOOK_TURNSTILE_TERMS_URL', 'https://www.cloudflare.com/website-terms/' );
// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Link to the Cloudflare Turnstile setup guide, not a loaded resource.
define( 'ZZALGUN_GBOOK_TURNSTILE_GUIDE_URL', 'https://developers.cloudflare.com/turnstile/get-started/' );

/**
 * Site Key·Secret Key 형식 검사. 영문·숫자·_·- 만, 10~128자. 값은 바꾸지 않습니다.
 *
 * @param mixed $key 키 값.
 * @return bool
 */
function zzalgun_gbook_turnstile_key_is_valid( $key ) {
	return is_string( $key ) && 1 === preg_match( '/\A[0-9A-Za-z_\-]{10,128}\z/', $key );
}

/**
 * 저장된 Turnstile 설정 (zzalgun_gbook_settings 안의 turnstile_* 키).
 *
 * @return array { enabled: bool, site_key: string, secret_key: string }
 */
function zzalgun_gbook_turnstile_settings() {
	$settings = get_option( ZZALGUN_GBOOK_SETTINGS_OPTION, array() );
	$settings = is_array( $settings ) ? $settings : array();

	return array(
		'enabled'    => isset( $settings['turnstile_enabled'] ) && true === $settings['turnstile_enabled'],
		'site_key'   => isset( $settings['turnstile_site_key'] ) && is_string( $settings['turnstile_site_key'] ) ? $settings['turnstile_site_key'] : '',
		'secret_key' => isset( $settings['turnstile_secret_key'] ) && is_string( $settings['turnstile_secret_key'] ) ? $settings['turnstile_secret_key'] : '',
	);
}

/**
 * 관리자가 Turnstile을 켰는지 (키 완성 여부와 무관). 켜져 있으면 등록 처리에서 검증을 건너뛰지 않습니다.
 *
 * @return bool
 */
function zzalgun_gbook_turnstile_is_enabled() {
	$settings = zzalgun_gbook_turnstile_settings();

	return $settings['enabled'];
}

/**
 * 켜져 있고 두 키가 모두 올바른 형식인지 (위젯·스크립트 출력 조건).
 *
 * @return bool
 */
function zzalgun_gbook_turnstile_is_ready() {
	$settings = zzalgun_gbook_turnstile_settings();

	return $settings['enabled'] && zzalgun_gbook_turnstile_key_is_valid( $settings['site_key'] ) && zzalgun_gbook_turnstile_key_is_valid( $settings['secret_key'] );
}

/**
 * 공식 Turnstile 스크립트를 한 번 등록합니다 (버전 쿼리 없이 공식 주소 그대로, defer).
 *
 * @return void
 */
function zzalgun_gbook_turnstile_enqueue_script() {
	if ( ! zzalgun_gbook_turnstile_is_ready() || wp_script_is( 'zzalgun-gbook-turnstile', 'enqueued' ) ) {
		return;
	}

	// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Cloudflare 공식 스크립트는 주소를 바꾸지 않고 불러와야 합니다.
	wp_enqueue_script(
		'zzalgun-gbook-turnstile',
		ZZALGUN_GBOOK_TURNSTILE_SCRIPT,
		array(),
		null,
		array(
			'in_footer' => false,
			'strategy'  => 'defer',
		)
	);
}

/**
 * 방명록 본체가 있는 공개 Page 요청에서만 스크립트를 head에 등록합니다 (wp_enqueue_scripts).
 * 일반 페이지, 게시글, 최근 방명록만 있는 화면, 관리자 화면에서는 불러오지 않습니다.
 *
 * @return void
 */
function zzalgun_gbook_turnstile_enqueue_assets() {
	if ( null !== zzalgun_gbook_get_submission_post() ) {
		zzalgun_gbook_turnstile_enqueue_script();
	}
}

/**
 * 작성 양식 안의 Turnstile 위젯과 개인정보 안내 HTML. 준비되지 않았으면 빈 문자열입니다.
 *
 * @return string
 */
function zzalgun_gbook_turnstile_widget_html() {
	if ( ! zzalgun_gbook_turnstile_is_ready() ) {
		return '';
	}

	zzalgun_gbook_turnstile_enqueue_script();

	$settings = zzalgun_gbook_turnstile_settings();

	$html  = '<div class="zzalgun-gbook-turnstile">';
	$html .= '<div class="cf-turnstile" data-sitekey="' . esc_attr( $settings['site_key'] ) . '" data-action="' . esc_attr( ZZALGUN_GBOOK_TURNSTILE_ACTION ) . '" data-theme="auto" data-language="auto" data-size="flexible"></div>';
	$html .= '<p class="zzalgun-gbook-turnstile-note">' . esc_html__( 'This form uses Cloudflare Turnstile to block spam. Cloudflare may receive your IP address and browser information for this check.', 'zzalgun-guestbook' ) . ' ';
	$html .= '<a href="' . esc_url( ZZALGUN_GBOOK_TURNSTILE_PRIVACY_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Cloudflare Privacy Policy', 'zzalgun-guestbook' ) . '</a></p>';
	$html .= '</div>';

	return $html;
}

/**
 * 검증에 기대하는 hostname 목록. 요청의 Host 헤더가 아니라 WordPress 설정(home_url·site_url)에서 구합니다.
 *
 * @return array 소문자 hostname 목록.
 */
function zzalgun_gbook_turnstile_expected_hosts() {
	$hosts = array();

	foreach ( array( home_url(), site_url() ) as $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( is_string( $host ) && '' !== $host ) {
			$hosts[] = strtolower( $host );
		}
	}

	return array_values( array_unique( $hosts ) );
}

/**
 * 응답 토큰을 서버에서 검증합니다 (Siteverify). 토큰 값은 바꾸지 않고 형식만 확인합니다.
 *
 * @param mixed $token 방문자 브라우저가 보낸 cf-turnstile-response 값 (wp_unslash 후).
 * @return string ok / missing / invalid / config / unavailable / failed
 */
function zzalgun_gbook_turnstile_verify( $token ) {
	if ( null === $token || '' === $token ) {
		return 'missing';
	}
	if ( ! is_string( $token ) || strlen( $token ) > ZZALGUN_GBOOK_TURNSTILE_TOKEN_MAX || 1 !== preg_match( '/\A[\x21-\x7E]+\z/', $token ) ) {
		return 'invalid';
	}

	$settings = zzalgun_gbook_turnstile_settings();
	$hosts    = zzalgun_gbook_turnstile_expected_hosts();
	if ( ! zzalgun_gbook_turnstile_key_is_valid( $settings['secret_key'] ) || array() === $hosts ) {
		return 'config';
	}

	$response = wp_remote_post(
		ZZALGUN_GBOOK_TURNSTILE_VERIFY_URL,
		array(
			'timeout'             => 10,
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => 65536,
			'headers'             => array( 'Accept' => 'application/json' ),
			'body'                => array(
				'secret'   => $settings['secret_key'],
				'response' => $token,
			),
		)
	);

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return 'unavailable';
	}

	$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $data ) || ! array_key_exists( 'success', $data ) ) {
		return 'unavailable';
	}
	if ( true !== $data['success'] ) {
		return 'failed';
	}
	if ( ! isset( $data['hostname'] ) || ! is_string( $data['hostname'] ) || ! in_array( strtolower( $data['hostname'] ), $hosts, true ) ) {
		return 'failed';
	}
	if ( ! isset( $data['action'] ) || ZZALGUN_GBOOK_TURNSTILE_ACTION !== $data['action'] ) {
		return 'failed';
	}

	return 'ok';
}
