<?php
/**
 * ZZALGUN Guestbook
 * Designed & Developed by ZZALGUN
 * Copyright (C) 2026 ZZALGUN
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Website: https://www.zzalgun.com/
 * Plugin: https://www.zzalgun.com/projects/guestbook/
 *
 * 관리자 화면: ZZALGUN 공통 메뉴, Guestbook 하위 메뉴(방명록 관리 탭·환경 설정 탭·사용 설명서 탭).
 *
 * 설계 기준: docs/architecture-v0.1.md B.11.4, B.14 (E-18B), B.14.14~B.14.16, C.4
 *
 * - 상위 메뉴 `zzalgun`이 없을 때만 등록하고, 이미 있으면 기존 등록과 콜백을 보존합니다 (B.14.1).
 * - 목록: 전체·공개·비공개 필터, 30 / 60 / 100개씩 보기(기본 30), id 최신순,
 *   필터별 COUNT를 이용한 숫자형 페이지네이션 (GBOOK-33).
 * - 개별·일괄 조치(공개 전환·비공개 전환·영구 삭제): 서버 측 확인 화면 → admin-post.php 최종 POST.
 *   manage_options, 확인 단계 nonce, 작업 종류와 정확한 ID 집합에 묶인 최종 nonce, 최대 100개,
 *   행별 조건부 UPDATE·DELETE, 실제 결과 건수 안내 (GBOOK-33).
 * - 설정: Settings API, zzalgun_gbook_settings['per_page'] 5 / 10 / 20, 다른 키 보존 (B.14.8).
 * - DB 오류 표시 상태는 try/finally로 복원하고, 예외는 그대로 전파합니다 (B.14.9).
 * - 다른 ZZALGUN 플러그인의 파일·함수에 의존하지 않습니다.
 *
 * @package ZZALGUN_Guestbook
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ZZALGUN_GBOOK_MENU_SLUG', 'zzalgun' );
define( 'ZZALGUN_GBOOK_ADMIN_SLUG', 'zzalgun-guestbook' );
define( 'ZZALGUN_GBOOK_ADMIN_PER_PAGE_DEFAULT', 30 );
define( 'ZZALGUN_GBOOK_BULK_MAX', 100 );
define( 'ZZALGUN_GBOOK_SETTINGS_GROUP', 'zzalgun_gbook_settings_group' );
define( 'ZZALGUN_GBOOK_FILTER_PARAM', 'zzalgun_gbook_filter' );
define( 'ZZALGUN_GBOOK_PER_PAGE_PARAM', 'zzalgun_gbook_per_page' );
define( 'ZZALGUN_GBOOK_RESULT_PARAM', 'zzalgun_gbook_result' );
define( 'ZZALGUN_GBOOK_DONE_PARAM', 'zzalgun_gbook_done' );

// 공통 ZZALGUN SVG 원본 (B.14.1의 4번 S1). path·크기·색상을 바꾸지 않습니다.
define( 'ZZALGUN_GBOOK_ICON_SVG', '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20"><path fill="black" d="M3 3h14v2.6L7.4 14.4H17V17H3v-2.6L12.6 5.6H3z"/></svg>' );

/**
 * 관리자 훅을 등록합니다 (plugins_loaded, B.14.12).
 *
 * 조치 훅과 Settings API는 admin_menu 콜백에 종속시키지 않습니다. 비로그인용 admin_post_nopriv_ 핸들러는 없습니다.
 *
 * @return void
 */
function zzalgun_gbook_admin_bootstrap() {
	add_action( 'admin_menu', 'zzalgun_gbook_admin_register_menu', 10 );
	add_action( 'admin_menu', 'zzalgun_gbook_admin_remove_duplicate_submenu', 999 );
	add_action( 'admin_init', 'zzalgun_gbook_admin_register_settings' );
	// 설정 옵션(Turnstile Secret Key 포함)을 저장할 때 자동 로드에서 뺍니다 (GBOOK-37). 저장하지 않은 기존 옵션은 바꾸지 않습니다.
	add_action( 'add_option_' . ZZALGUN_GBOOK_SETTINGS_OPTION, 'zzalgun_gbook_admin_settings_no_autoload' );
	add_action( 'update_option_' . ZZALGUN_GBOOK_SETTINGS_OPTION, 'zzalgun_gbook_admin_settings_no_autoload' );
	// 공개 화면에 영향을 주는 설정이 실제로 바뀌었을 때(update_option_은 값이 바뀐 경우에만 실행) 방명록 화면 캐시를 비웁니다 (GBOOK-40).
	add_action( 'add_option_' . ZZALGUN_GBOOK_SETTINGS_OPTION, 'zzalgun_gbook_clean_page_caches' );
	add_action( 'update_option_' . ZZALGUN_GBOOK_SETTINGS_OPTION, 'zzalgun_gbook_clean_page_caches' );
	// 개인정보 처리방침 가이드에 제안 문구만 등록합니다. 사이트 처리방침을 게시·수정하지 않습니다 (GBOOK-36).
	add_action( 'admin_init', 'zzalgun_gbook_privacy_policy_content' );
	add_action( 'admin_enqueue_scripts', 'zzalgun_gbook_admin_enqueue_assets' );
	add_action( 'admin_post_zzalgun_gbook_apply', 'zzalgun_gbook_admin_handle_apply' );
	add_filter( 'plugin_action_links_' . plugin_basename( ZZALGUN_GBOOK_FILE ), 'zzalgun_gbook_admin_action_links' );
}

/**
 * Guestbook 관리자 페이지의 훅 이름을 저장하거나 돌려줍니다.
 *
 * @param string|null $set 저장할 값. null이면 읽기만 합니다.
 * @return string
 */
function zzalgun_gbook_admin_page_hook( $set = null ) {
	static $hook = '';

	if ( null !== $set ) {
		$hook = (string) $set;
	}

	return $hook;
}

/**
 * 공통 상위 메뉴(없을 때만)와 Guestbook 하위 메뉴를 등록합니다 (admin_menu 우선순위 10).
 *
 * @return void
 */
function zzalgun_gbook_admin_register_menu() {
	if ( empty( $GLOBALS['admin_page_hooks'][ ZZALGUN_GBOOK_MENU_SLUG ] ) ) {
		add_menu_page(
			'ZZALGUN',
			'ZZALGUN',
			'manage_options',
			ZZALGUN_GBOOK_MENU_SLUG,
			'zzalgun_gbook_admin_render_hub',
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- 공통 메뉴 아이콘 SVG의 data URI 인코딩 (S1).
			'data:image/svg+xml;base64,' . base64_encode( ZZALGUN_GBOOK_ICON_SVG ),
			58
		);
	}

	$hook = add_submenu_page(
		ZZALGUN_GBOOK_MENU_SLUG,
		'ZZALGUN Guestbook',
		'Guestbook',
		'manage_options',
		ZZALGUN_GBOOK_ADMIN_SLUG,
		'zzalgun_gbook_admin_render_page'
	);

	if ( is_string( $hook ) && '' !== $hook ) {
		zzalgun_gbook_admin_page_hook( $hook );
		add_action( 'load-' . $hook, 'zzalgun_gbook_admin_load_page' );
	}
}

/**
 * WordPress가 자동으로 만든 상위 이름과 같은 하위 메뉴를 제거합니다 (admin_menu 우선순위 999, B.11.4).
 *
 * @return void
 */
function zzalgun_gbook_admin_remove_duplicate_submenu() {
	remove_submenu_page( ZZALGUN_GBOOK_MENU_SLUG, ZZALGUN_GBOOK_MENU_SLUG );
}

/**
 * 상위 허브(직접 URL 접근용 예비 화면, H1·H-A). Guestbook이 상위 메뉴를 만든 경우에만 쓰입니다.
 *
 * 현재 요청에 등록된 ZZALGUN 하위 메뉴 중 접근 권한이 있는 항목만 링크로 보여 줍니다.
 *
 * @return void
 */
function zzalgun_gbook_admin_render_hub() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'zzalgun-guestbook' ), '', array( 'response' => 403 ) );
	}

	global $submenu;

	$items = ( isset( $submenu[ ZZALGUN_GBOOK_MENU_SLUG ] ) && is_array( $submenu[ ZZALGUN_GBOOK_MENU_SLUG ] ) ) ? $submenu[ ZZALGUN_GBOOK_MENU_SLUG ] : array();
	$links = array();

	foreach ( $items as $item ) {
		if ( ! is_array( $item ) || ! isset( $item[0], $item[1], $item[2] ) || ! is_string( $item[2] ) ) {
			continue;
		}
		if ( ZZALGUN_GBOOK_MENU_SLUG === $item[2] || ! current_user_can( $item[1] ) ) {
			continue;
		}
		$links[] = array(
			'title' => wp_strip_all_tags( (string) $item[0] ),
			'url'   => add_query_arg( 'page', rawurlencode( $item[2] ), admin_url( 'admin.php' ) ),
		);
	}

	echo '<div class="wrap">';
	echo '<h1>ZZALGUN</h1>';

	if ( array() === $links ) {
		echo '<p>' . esc_html__( 'No ZZALGUN tools are available for your account.', 'zzalgun-guestbook' ) . '</p>';
	} else {
		echo '<p>' . esc_html__( 'ZZALGUN tools on this site:', 'zzalgun-guestbook' ) . '</p>';
		echo '<ul>';
		foreach ( $links as $link ) {
			echo '<li><a href="' . esc_url( $link['url'] ) . '">' . esc_html( $link['title'] ) . '</a></li>';
		}
		echo '</ul>';
	}

	echo '</div>';
}

/**
 * Settings API 등록 (admin_init, B.14.8).
 *
 * 등록할 때 default 인자는 넘기지 않습니다. 방문자 화면의 get_option() 기본값 동작을 바꾸지 않기 위해서입니다.
 *
 * @return void
 */
function zzalgun_gbook_admin_register_settings() {
	register_setting(
		ZZALGUN_GBOOK_SETTINGS_GROUP,
		ZZALGUN_GBOOK_SETTINGS_OPTION,
		array(
			'type'              => 'array',
			'sanitize_callback' => 'zzalgun_gbook_admin_sanitize_settings',
			'show_in_rest'      => false,
		)
	);
}

/**
 * 설정 정제 콜백.
 *
 * - per_page는 5 / 10 / 20만 저장합니다. 그 밖의 값은 저장을 거부하고 기존 값을 유지합니다.
 * - 게시 방식·삭제 정책 라디오는 zzalgun_gbook_admin_sanitize_choices()가 엄격하게 검증합니다 (v1.1.0).
 * - 기존 배열의 다른 키는 보존하며, 폼에서 들어온 다른 키는 받지 않습니다.
 * - 첫 저장 때 콜백이 두 번 호출될 수 있어 오류 안내는 한 번만 등록합니다 (E-20).
 *
 * @param mixed $input 제출된 값.
 * @return array
 */
function zzalgun_gbook_admin_sanitize_settings( $input ) {
	static $notified = false;
	static $rejected = false;

	$current = get_option( ZZALGUN_GBOOK_SETTINGS_OPTION, array() );
	if ( ! is_array( $current ) ) {
		$current = array();
	}

	// 같은 요청에서 이미 저장을 거부했다면 (첫 저장 때의 두 번째 호출 등) 추가 안내 없이 기존 값을 유지합니다.
	if ( $rejected ) {
		return $current;
	}

	$raw   = ( is_array( $input ) && isset( $input['per_page'] ) ) ? $input['per_page'] : null;
	$value = null;

	if ( is_int( $raw ) && in_array( $raw, array( 5, 10, 20 ), true ) ) {
		$value = $raw;
	} elseif ( is_string( $raw ) && in_array( $raw, array( '5', '10', '20' ), true ) ) {
		$value = (int) $raw;
	}

	if ( null === $value ) {
		if ( ! $notified ) {
			add_settings_error(
				ZZALGUN_GBOOK_SETTINGS_OPTION,
				'zzalgun_gbook_per_page_invalid',
				__( 'Entries per page must be 5, 10 or 20. The previous setting was kept.', 'zzalgun-guestbook' ),
				'error'
			);
			$notified = true;
		}
		$rejected = true;
		return $current;
	}

	// 게시 방식과 삭제 정책 (v1.1.0, 라디오): 값이 없으면 저장된 값을 유지하고, 허용되지 않은 값(배열·다른 문자열)은 전체 저장을 거부합니다.
	$choices = zzalgun_gbook_admin_sanitize_choices( $input, $current );
	if ( null === $choices ) {
		if ( ! $notified ) {
			add_settings_error(
				ZZALGUN_GBOOK_SETTINGS_OPTION,
				'zzalgun_gbook_choice_invalid',
				__( 'The publishing or data management setting was not valid. The settings were not saved.', 'zzalgun-guestbook' ),
				'error'
			);
			$notified = true;
		}
		$rejected = true;
		return $current;
	}

	// 날짜 형식 (v1.1.0, 허용 목록 키만): 값이 없으면 저장된 값을 유지하고, 허용되지 않은 값은 전체 저장을 거부합니다.
	$date_format = zzalgun_gbook_admin_sanitize_date_format( $input, $current );
	if ( false === $date_format ) {
		if ( ! $notified ) {
			add_settings_error(
				ZZALGUN_GBOOK_SETTINGS_OPTION,
				'zzalgun_gbook_date_format_invalid',
				__( 'The date format was not valid. The settings were not saved.', 'zzalgun-guestbook' ),
				'error'
			);
			$notified = true;
		}
		$rejected = true;
		return $current;
	}
	if ( null !== $date_format ) {
		$choices['date_format'] = $date_format;
	} else {
		unset( $current['date_format'] );
	}

	$turnstile = zzalgun_gbook_admin_sanitize_turnstile( $input, $current );
	if ( null === $turnstile ) {
		$rejected = true;
		return $current;
	}

	$current['per_page'] = $value;

	// 화면 표시 체크박스 (GBOOK-34): 체크하면 true, 체크하지 않으면 false. 두 번째 호출의 bool 값도 그대로 인정합니다.
	foreach ( array( 'hide_page_title', 'show_credit' ) as $flag ) {
		$current[ $flag ] = is_array( $input ) && isset( $input[ $flag ] ) && in_array( $input[ $flag ], array( '1', 1, true ), true );
	}

	// 이전 플러그인 삭제 때 테이블이나 설정을 지우지 못했다는 표시는 관리자가 설정을 다시 저장하면 지웁니다 (안내 확인).
	unset( $current['uninstall_drop_failed'], $current['uninstall_incomplete'] );

	return array_merge( $current, $choices, $turnstile );
}

/**
 * 라디오 설정 정제 (v1.1.0): 게시 방식(publish_mode)과 플러그인 삭제 시 데이터 정책(delete_data_on_uninstall).
 *
 * - 키가 없으면 저장된 값을 유지합니다 (없던 값은 기본 동작: 즉시 게시, 보존).
 * - publish_mode: 문자열 'immediate' / 'approval'만 허용합니다.
 * - delete_data_on_uninstall: '1'(모두 삭제) / '0'(보존)과 정제 결과인 bool만 허용합니다.
 * - 그 밖의 값(배열, 다른 문자열, 숫자 등)이 하나라도 있으면 null을 돌려 전체 저장을 거부합니다.
 * 저장만으로는 아무 데이터도 지우지 않습니다 (삭제 정책은 uninstall.php에서만 사용).
 *
 * @param mixed $input   제출된 값.
 * @param array $current 저장된 설정.
 * @return array|null publish_mode, delete_data_on_uninstall (저장된 값이 있거나 제출된 키만).
 */
function zzalgun_gbook_admin_sanitize_choices( $input, $current ) {
	$input = is_array( $input ) ? $input : array();
	$out   = array();

	if ( array_key_exists( 'publish_mode', $input ) ) {
		if ( ! is_string( $input['publish_mode'] ) || ! in_array( $input['publish_mode'], array( 'immediate', 'approval' ), true ) ) {
			return null;
		}
		$out['publish_mode'] = $input['publish_mode'];
	} elseif ( isset( $current['publish_mode'] ) ) {
		$out['publish_mode'] = 'approval' === $current['publish_mode'] ? 'approval' : 'immediate';
	}

	if ( array_key_exists( 'delete_data_on_uninstall', $input ) ) {
		$raw = $input['delete_data_on_uninstall'];
		if ( '1' === $raw || true === $raw ) {
			$out['delete_data_on_uninstall'] = true;
		} elseif ( '0' === $raw || false === $raw ) {
			$out['delete_data_on_uninstall'] = false;
		} else {
			return null;
		}
	} elseif ( isset( $current['delete_data_on_uninstall'] ) ) {
		$out['delete_data_on_uninstall'] = in_array( $current['delete_data_on_uninstall'], array( true, 1, '1' ), true );
	}

	return $out;
}

/**
 * 날짜 형식 정제 (v1.1.0). ZZALGUN_GBOOK_DATE_FORMATS의 키 문자열만 허용합니다 (임의 PHP 날짜 형식은 받지 않음).
 *
 * @param mixed $input   제출된 값.
 * @param array $current 저장된 설정.
 * @return string|null|false 저장할 키, 저장할 값 없음(null), 허용되지 않은 값(false).
 */
function zzalgun_gbook_admin_sanitize_date_format( $input, $current ) {
	$input = is_array( $input ) ? $input : array();

	if ( array_key_exists( 'date_format', $input ) ) {
		$raw = $input['date_format'];
		if ( ! is_string( $raw ) || ! array_key_exists( $raw, ZZALGUN_GBOOK_DATE_FORMATS ) ) {
			return false;
		}
		return $raw;
	}

	// 키가 없으면 저장된 값을 유지합니다 (저장된 값이 허용 목록 밖이면 버려 기본 동작으로 돌아갑니다).
	if ( isset( $current['date_format'] ) && is_string( $current['date_format'] ) && array_key_exists( $current['date_format'], ZZALGUN_GBOOK_DATE_FORMATS ) ) {
		return $current['date_format'];
	}

	return null;
}

/**
 * 설정 옵션의 자동 로드를 끕니다 (add_option_/update_option_ 액션, GBOOK-37).
 *
 * 설정은 방명록 Page·관리자 화면에서만 읽으므로, 다른 모든 요청에서 Secret Key가 메모리(alloptions)에 올라가지 않게 합니다.
 * wp_set_option_autoload()는 옵션 값을 바꾸지 않으며 update_option_ 액션을 다시 부르지 않습니다.
 *
 * @return void
 */
function zzalgun_gbook_admin_settings_no_autoload() {
	if ( function_exists( 'wp_set_option_autoload' ) ) {
		wp_set_option_autoload( ZZALGUN_GBOOK_SETTINGS_OPTION, false );
	}
}

/**
 * Turnstile 설정 정제 (GBOOK-35). 잘못되면 오류 안내를 등록하고 null(전체 저장 거부)을 돌려줍니다.
 *
 * - 키는 영문·숫자·_·- 10~128자만 받습니다. 값은 앞뒤 공백 제거 외에 바꾸지 않습니다.
 * - Secret Key 입력이 비어 있으면 저장된 키를 유지합니다. 제거는 "저장된 비밀 키 제거" 체크로만 합니다.
 * - 사용을 켠 상태에서는 두 키가 모두 있어야 하므로, 사용 중인 키를 실수로 지울 수 없습니다.
 * - 오류 안내에는 입력한 키 값을 넣지 않습니다.
 *
 * @param mixed $input   제출된 값.
 * @param array $current 저장된 설정.
 * @return array|null turnstile_enabled, turnstile_site_key, turnstile_secret_key.
 */
function zzalgun_gbook_admin_sanitize_turnstile( $input, $current ) {
	$input = is_array( $input ) ? $input : array();

	$enabled  = isset( $input['turnstile_enabled'] ) && in_array( $input['turnstile_enabled'], array( '1', 1, true ), true );
	$remove   = isset( $input['turnstile_remove_secret'] ) && in_array( $input['turnstile_remove_secret'], array( '1', 1, true ), true );
	$site_was = isset( $current['turnstile_site_key'] ) && is_string( $current['turnstile_site_key'] ) ? $current['turnstile_site_key'] : '';
	// 입력란이 제출되지 않았으면(Turnstile을 끈 상태에서 disabled 처리된 입력란 등) 저장된 Site Key를 유지합니다 (GBOOK-37).
	$site      = array_key_exists( 'turnstile_site_key', $input ) ? ( is_string( $input['turnstile_site_key'] ) ? trim( $input['turnstile_site_key'] ) : '' ) : $site_was;
	$secret_in = isset( $input['turnstile_secret_key'] ) && is_string( $input['turnstile_secret_key'] ) ? trim( $input['turnstile_secret_key'] ) : '';
	$existing  = isset( $current['turnstile_secret_key'] ) && is_string( $current['turnstile_secret_key'] ) ? $current['turnstile_secret_key'] : '';

	if ( ( '' !== $site && ! zzalgun_gbook_turnstile_key_is_valid( $site ) ) || ( '' !== $secret_in && ! zzalgun_gbook_turnstile_key_is_valid( $secret_in ) ) ) {
		add_settings_error(
			ZZALGUN_GBOOK_SETTINGS_OPTION,
			'zzalgun_gbook_turnstile_key_invalid',
			__( 'Turnstile keys must be 10 to 128 characters long and use only letters, numbers, hyphens and underscores. The settings were not saved.', 'zzalgun-guestbook' ),
			'error'
		);
		return null;
	}

	$secret = '' !== $secret_in ? $secret_in : ( $remove ? '' : $existing );

	if ( $enabled && ( '' === $site || '' === $secret ) ) {
		add_settings_error(
			ZZALGUN_GBOOK_SETTINGS_OPTION,
			'zzalgun_gbook_turnstile_keys_required',
			__( 'To use Cloudflare Turnstile, both the site key and the secret key are required. The settings were not saved.', 'zzalgun-guestbook' ),
			'error'
		);
		return null;
	}

	return array(
		'turnstile_enabled'    => $enabled,
		'turnstile_site_key'   => $site,
		'turnstile_secret_key' => $secret,
	);
}

/**
 * 플러그인 목록의 ZZALGUN Guestbook 항목에 환경 설정 바로가기를 추가합니다 (이 플러그인 전용 필터).
 *
 * @param array $links 기존 동작 링크.
 * @return array
 */
function zzalgun_gbook_admin_action_links( $links ) {
	if ( ! is_array( $links ) || ! current_user_can( 'manage_options' ) ) {
		return $links;
	}

	array_unshift( $links, '<a href="' . esc_url( zzalgun_gbook_admin_url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Settings', 'zzalgun-guestbook' ) . '</a>' );

	return $links;
}

/**
 * Guestbook 관리자 화면에서만 최소 인라인 CSS·JS를 등록합니다. 외부 CSS·JS 파일은 쓰지 않습니다.
 *
 * JavaScript는 선택 건수 표시·전체 선택·빈 일괄 작업 제출 방지만 맡습니다. 모든 검증은 서버에서 다시 합니다.
 *
 * @param string $hook_suffix 현재 관리자 화면의 훅 이름.
 * @return void
 */
function zzalgun_gbook_admin_enqueue_assets( $hook_suffix ) {
	$page_hook = zzalgun_gbook_admin_page_hook();

	if ( '' === $page_hook || $hook_suffix !== $page_hook ) {
		return;
	}

	// 관리자 스타일은 assets/css/admin.css (Guestbook 관리자 화면에서만 로드).
	wp_enqueue_style( 'zzalgun-gbook-admin', zzalgun_gbook_asset_url( 'assets/css/admin.css' ), array(), zzalgun_gbook_asset_version( 'assets/css/admin.css' ) );

	$js = '(function(){'
		. 'var form=document.getElementById("zzalgun-gbook-bulk-form");if(!form){return;}'
		. 'var boxes=Array.prototype.slice.call(form.querySelectorAll(".zzalgun-gbook-admin-check"));'
		. 'var alls=Array.prototype.slice.call(document.querySelectorAll(".zzalgun-gbook-admin-check-all"));'
		. 'var count=document.getElementById("zzalgun-gbook-selected-count");'
		. 'var message=document.getElementById("zzalgun-gbook-bulk-message");'
		. 'var action=document.getElementById("zzalgun-gbook-bulk-action");'
		. 'var max=parseInt(form.getAttribute("data-max"),10)||100;'
		. 'function selected(){return boxes.filter(function(b){return b.checked;}).length;}'
		. 'function update(){var n=selected();'
		. 'alls.forEach(function(a){a.checked=n>0&&n===boxes.length;a.indeterminate=n>0&&n<boxes.length;});'
		. 'if(count){count.textContent=(count.getAttribute("data-template")||"%s").replace("%s",String(n));}'
		. 'if(message&&n>0){message.textContent="";}}'
		. 'alls.forEach(function(a){a.addEventListener("change",function(){boxes.forEach(function(b){b.checked=a.checked;});update();});});'
		. 'boxes.forEach(function(b){b.addEventListener("change",update);});'
		. 'form.addEventListener("submit",function(e){var s=e.submitter;if(s&&"zzalgun_gbook_single"===s.name){return;}'
		. 'var n=selected();if(!action||""===action.value||0===n||n>max){e.preventDefault();'
		. 'if(message){message.textContent=message.getAttribute("data-message")||"";}}});'
		. 'update();}());';

	// 사용 설명서의 숏코드 입력란: 누르면 전체 선택 (복사는 사용자가 직접 합니다).
	$js = '(function(){Array.prototype.forEach.call(document.querySelectorAll(".zzalgun-gbook-admin-code"),function(f){'
		. 'f.addEventListener("focus",function(){f.select();});f.addEventListener("click",function(){f.select();});});}());'
		// Turnstile를 끈 상태에서는 키 입력란을 disabled로 표시합니다. JavaScript가 없으면 입력란은 그대로 쓸 수 있고,
		// disabled 입력란은 제출되지 않으므로 서버가 저장된 키를 유지합니다 (zzalgun_gbook_admin_sanitize_turnstile).
		. '(function(){var c=document.getElementById("zzalgun-gbook-turnstile-enabled");if(!c){return;}'
		. 'var f=["zzalgun-gbook-turnstile-site-key","zzalgun-gbook-turnstile-secret-key"].map(function(i){return document.getElementById(i);}).filter(Boolean);'
		. 'function s(){f.forEach(function(e){e.disabled=!c.checked;});}c.addEventListener("change",s);s();}());'
		// 환경 설정: 입력을 바꾸면 "저장하지 않은 변경" 안내를 보여 줍니다 (저장된 상태 표시와 구분).
		. '(function(){var f=document.getElementById("zzalgun-gbook-settings-form"),n=document.getElementById("zzalgun-gbook-unsaved");if(!f||!n){return;}'
		. 'function u(){n.hidden=false;}f.addEventListener("change",u);f.addEventListener("input",u);}());'
		. $js;

	wp_register_script( 'zzalgun-gbook-admin', false, array(), ZZALGUN_GBOOK_VERSION, true );
	wp_enqueue_script( 'zzalgun-gbook-admin' );
	wp_add_inline_script( 'zzalgun-gbook-admin', $js );
}

/**
 * 현재 요청이 POST인지 확인합니다.
 *
 * @return bool
 */
function zzalgun_gbook_admin_is_post() {
	return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
}

/**
 * POST 문자열 값. 배열 등은 빈 문자열입니다. 호출한 쪽에서 화이트리스트·정규식으로 검증합니다.
 *
 * @param string $key 필드 이름.
 * @return string
 */
function zzalgun_gbook_admin_posted( $key ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 상태 변경 단계마다 호출한 쪽에서 nonce를 검증합니다.
	if ( ! isset( $_POST[ $key ] ) ) {
		return '';
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 호출한 쪽에서 화이트리스트·정규식으로 검증합니다.
	$value = wp_unslash( $_POST[ $key ] );

	return is_string( $value ) ? $value : '';
}

/**
 * POST 배열 값. 없으면 빈 배열, 배열이 아니면 null입니다. 요소는 호출한 쪽에서 검증합니다.
 *
 * @param string $key 필드 이름.
 * @return array|null
 */
function zzalgun_gbook_admin_posted_list( $key ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- 호출한 쪽에서 nonce를 검증합니다.
	if ( ! isset( $_POST[ $key ] ) ) {
		return array();
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- zzalgun_gbook_admin_id_list_from()에서 검증합니다.
	$value = wp_unslash( $_POST[ $key ] );

	return is_array( $value ) ? $value : null;
}

/**
 * GET 문자열 값 (읽기 전용 화면 이동 값). 배열 등은 빈 문자열입니다.
 *
 * @param string $key 파라미터 이름.
 * @return string
 */
function zzalgun_gbook_admin_query( $key ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 읽기 전용 화면 값이며 호출한 쪽에서 화이트리스트로 검증합니다.
	if ( ! isset( $_GET[ $key ] ) ) {
		return '';
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 호출한 쪽에서 화이트리스트로 검증합니다.
	$value = wp_unslash( $_GET[ $key ] );

	return is_string( $value ) ? $value : '';
}

/**
 * 탭 값: entries(기본) / settings / guide. 그 밖의 값은 entries입니다.
 *
 * @return string
 */
function zzalgun_gbook_admin_tab() {
	$tab = zzalgun_gbook_admin_query( 'tab' );

	return in_array( $tab, array( 'settings', 'guide' ), true ) ? $tab : 'entries';
}

/**
 * 상태 필터 값: all(기본) / public / private. 잘못된 값은 all입니다 (B.14.4).
 *
 * @param string $value 원본 값.
 * @return string
 */
function zzalgun_gbook_admin_filter_from( $value ) {
	return in_array( $value, array( 'public', 'private' ), true ) ? $value : 'all';
}

/**
 * 관리자 목록 표시 개수: 30(기본) / 60 / 100. 그 밖의 값은 30입니다.
 *
 * @param string $value 원본 값.
 * @return int
 */
function zzalgun_gbook_admin_per_page_from( $value ) {
	return in_array( $value, array( '30', '60', '100' ), true ) ? (int) $value : ZZALGUN_GBOOK_ADMIN_PER_PAGE_DEFAULT;
}

/**
 * 관리자 페이지 번호. 1 이상의 10진수(최대 15자리)만 허용하고, 그 밖의 값은 1입니다.
 *
 * 15자리 제한으로 OFFSET 계산이 PHP 정수 범위를 넘지 않습니다. 화면에서는 실제 마지막 페이지로 다시 제한합니다.
 *
 * @param string $value 원본 값.
 * @return int
 */
function zzalgun_gbook_admin_page_from( $value ) {
	if ( ! is_string( $value ) || 1 !== preg_match( '/\A[1-9][0-9]{0,14}\z/', $value ) ) {
		return 1;
	}

	return (int) $value;
}

/**
 * 게시글 ID. BIGINT UNSIGNED 범위의 양의 10진수 문자열만 허용하고 정수로 바꾸지 않습니다. 그 밖의 값은 빈 문자열입니다.
 *
 * @param string $value 원본 값.
 * @return string
 */
function zzalgun_gbook_admin_id_from( $value ) {
	if ( ! is_string( $value ) || 1 !== preg_match( '/\A[1-9][0-9]{0,19}\z/', $value ) ) {
		return '';
	}

	if ( 20 === strlen( $value ) && strcmp( $value, '18446744073709551615' ) > 0 ) {
		return '';
	}

	return $value;
}

/**
 * ID 문자열을 숫자 크기 순으로 비교합니다 (정수 변환 없음).
 *
 * @param string $a ID.
 * @param string $b ID.
 * @return int
 */
function zzalgun_gbook_admin_compare_ids( $a, $b ) {
	if ( strlen( $a ) !== strlen( $b ) ) {
		return strlen( $a ) < strlen( $b ) ? -1 : 1;
	}

	return strcmp( $a, $b );
}

/**
 * 선택 ID 목록을 검증합니다. 1~100개의 순서 목록이어야 하고, 하나라도 잘못되었거나 중복이면 전체를 거부합니다(null).
 *
 * 돌려주는 목록은 정렬된 정규형이며, 최종 nonce는 이 목록과 작업 종류에 묶입니다.
 *
 * @param mixed $values 원본 값.
 * @return array|null
 */
function zzalgun_gbook_admin_id_list_from( $values ) {
	if ( ! is_array( $values ) || array() === $values || count( $values ) > ZZALGUN_GBOOK_BULK_MAX || array_values( $values ) !== $values ) {
		return null;
	}

	$ids = array();
	foreach ( $values as $value ) {
		$id = zzalgun_gbook_admin_id_from( is_string( $value ) ? $value : '' );
		if ( '' === $id || isset( $ids[ 'id:' . $id ] ) ) {
			return null;
		}
		$ids[ 'id:' . $id ] = $id;
	}

	$ids = array_values( $ids );
	usort( $ids, 'zzalgun_gbook_admin_compare_ids' );

	return $ids;
}

/**
 * 작업 종류: publish(공개 전환) / hide(비공개 전환) / delete(영구 삭제).
 *
 * @return array
 */
function zzalgun_gbook_admin_ops() {
	return array( 'publish', 'hide', 'delete' );
}

/**
 * 작업 이름.
 *
 * @param string $op 작업 종류.
 * @return string
 */
function zzalgun_gbook_admin_op_label( $op ) {
	if ( 'publish' === $op ) {
		return __( 'Make public', 'zzalgun-guestbook' );
	}
	if ( 'hide' === $op ) {
		return __( 'Make private', 'zzalgun-guestbook' );
	}

	return __( 'Delete permanently', 'zzalgun-guestbook' );
}

/**
 * 최종 요청 nonce 동작 이름: 작업 종류와 정렬된 정확한 ID 집합에 묶습니다.
 *
 * @param string $op  작업 종류.
 * @param array  $ids 정렬된 ID 목록.
 * @return string
 */
function zzalgun_gbook_admin_apply_nonce_action( $op, $ids ) {
	return 'zzalgun_gbook_apply_' . $op . '_' . implode( '-', $ids );
}

/**
 * Guestbook 관리자 화면 URL (이스케이프 전). 값은 모두 화이트리스트·정수입니다.
 *
 * @param array $args 추가 쿼리 인자.
 * @return string
 */
function zzalgun_gbook_admin_url( $args = array() ) {
	return add_query_arg( array_merge( array( 'page' => ZZALGUN_GBOOK_ADMIN_SLUG ), $args ), admin_url( 'admin.php' ) );
}

/**
 * 목록 URL. 유효한 필터·표시 개수·페이지와 검증된 결과 값만 넣습니다 (B.14.10).
 *
 * @param string $filter   필터.
 * @param int    $page     페이지.
 * @param int    $per_page 표시 개수.
 * @param array  $extra    결과 안내용 추가 인자 (호출한 쪽에서 검증한 값).
 * @return string
 */
function zzalgun_gbook_admin_list_url( $filter, $page, $per_page, $extra = array() ) {
	$args = array();

	if ( 'all' !== $filter ) {
		$args[ ZZALGUN_GBOOK_FILTER_PARAM ] = $filter;
	}
	if ( ZZALGUN_GBOOK_ADMIN_PER_PAGE_DEFAULT !== (int) $per_page ) {
		$args[ ZZALGUN_GBOOK_PER_PAGE_PARAM ] = (int) $per_page;
	}
	if ( $page > 1 ) {
		$args['paged'] = (int) $page;
	}

	return zzalgun_gbook_admin_url( array_merge( $args, $extra ) );
}

/**
 * 목록으로 PRG 리다이렉트합니다 (303).
 *
 * @param string $url 목록 URL.
 * @return void
 */
function zzalgun_gbook_admin_redirect( $url ) {
	wp_safe_redirect( $url, 303 );
	exit;
}

/**
 * 고정 안내 코드 (B.14.10). 화면 안내용이며 DB 처리 성공의 증거가 아닙니다.
 *
 * @return array 코드 => array( 알림 종류, 문구 ).
 */
function zzalgun_gbook_admin_results() {
	return array(
		'invalid_id'       => array( 'error', __( 'The request did not contain a valid entry ID. Nothing was changed.', 'zzalgun-guestbook' ) ),
		'nothing_selected' => array( 'warning', __( 'Select at least one entry and an action.', 'zzalgun-guestbook' ) ),
	);
}

/**
 * 결과 알림 1개를 출력합니다. wp_admin_notice()는 쓰지 않습니다 (B.14.10).
 *
 * @param string $type    success / warning / error.
 * @param string $message 이스케이프 전 문구.
 * @return void
 */
function zzalgun_gbook_admin_notice( $type, $message ) {
	$type = in_array( $type, array( 'success', 'warning', 'error' ), true ) ? $type : 'error';

	echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( $message ) . '</p></div>';
}

/**
 * 조치 결과 안내. 결과 URL의 값은 작업 종류 화이트리스트와 0~100 정수만 인정합니다.
 *
 * @return void
 */
function zzalgun_gbook_admin_render_result_notice() {
	$results = zzalgun_gbook_admin_results();
	$code    = zzalgun_gbook_admin_query( ZZALGUN_GBOOK_RESULT_PARAM );

	if ( isset( $results[ $code ] ) ) {
		zzalgun_gbook_admin_notice( $results[ $code ][0], $results[ $code ][1] );
		return;
	}

	$op = zzalgun_gbook_admin_query( ZZALGUN_GBOOK_DONE_PARAM );
	if ( ! in_array( $op, zzalgun_gbook_admin_ops(), true ) ) {
		return;
	}

	$counts = array();
	foreach ( array( 'ok', 'skip', 'missing', 'fail' ) as $key ) {
		$raw = zzalgun_gbook_admin_query( 'zzalgun_gbook_n_' . $key );
		if ( 1 !== preg_match( '/\A(?:0|[1-9][0-9]{0,2})\z/', $raw ) || (int) $raw > ZZALGUN_GBOOK_BULK_MAX ) {
			return;
		}
		$counts[ $key ] = (int) $raw;
	}

	$total = array_sum( $counts );
	if ( $total < 1 || $total > ZZALGUN_GBOOK_BULK_MAX ) {
		return;
	}

	if ( 'publish' === $op ) {
		/* translators: 1: number of changed entries, 2: number of selected entries. */
		$parts = array( sprintf( __( 'Made public: %1$s of %2$s selected.', 'zzalgun-guestbook' ), number_format_i18n( $counts['ok'] ), number_format_i18n( $total ) ) );
	} elseif ( 'hide' === $op ) {
		/* translators: 1: number of changed entries, 2: number of selected entries. */
		$parts = array( sprintf( __( 'Made private: %1$s of %2$s selected.', 'zzalgun-guestbook' ), number_format_i18n( $counts['ok'] ), number_format_i18n( $total ) ) );
	} else {
		/* translators: 1: number of deleted entries, 2: number of selected entries. */
		$parts = array( sprintf( __( 'Permanently deleted: %1$s of %2$s selected.', 'zzalgun-guestbook' ), number_format_i18n( $counts['ok'] ), number_format_i18n( $total ) ) );
	}

	if ( $counts['skip'] > 0 ) {
		/* translators: %s: number of entries. */
		$parts[] = sprintf( __( 'Unchanged because they were already in that state: %s.', 'zzalgun-guestbook' ), number_format_i18n( $counts['skip'] ) );
	}
	if ( $counts['missing'] > 0 ) {
		/* translators: %s: number of entries. */
		$parts[] = sprintf( __( 'Not found: %s.', 'zzalgun-guestbook' ), number_format_i18n( $counts['missing'] ) );
	}
	if ( $counts['fail'] > 0 ) {
		/* translators: %s: number of entries. */
		$parts[] = sprintf( __( 'Result could not be confirmed because of a database error: %s. Please check the list.', 'zzalgun-guestbook' ), number_format_i18n( $counts['fail'] ) );
	}

	if ( $counts['fail'] > 0 ) {
		$type = 'error';
	} elseif ( $counts['ok'] === $total ) {
		$type = 'success';
	} else {
		$type = 'warning';
	}

	zzalgun_gbook_admin_notice( $type, implode( ' ', $parts ) );
}

/**
 * 필터별 전체 글 수 (관리자 목록 페이지 수 계산용). 오류이면 null입니다.
 *
 * @param string $filter all / public / private.
 * @return int|null
 */
function zzalgun_gbook_admin_count_entries( $filter ) {
	global $wpdb;

	$table = zzalgun_gbook_table_name();
	$value = null;

	$show_errors = $wpdb->hide_errors();

	try {
		// 테이블 이름은 %i(식별자)로, 상태 조건은 고정 값으로 넣습니다. 사용자 입력이 들어가지 않습니다.
		if ( 'public' === $filter ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = 1', $table ) );
		} elseif ( 'private' === $filter ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = 0', $table ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$value = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		}
		$db_error = $wpdb->last_error;
	} finally {
		$wpdb->show_errors( $show_errors );
	}

	if ( '' !== $db_error || ! is_scalar( $value ) || 1 !== preg_match( '/\A(?:0|[1-9][0-9]{0,14})\z/', (string) $value ) ) {
		return null;
	}

	return (int) $value;
}

/**
 * 관리자 목록 한 페이지를 조회합니다 (B.14.9).
 *
 * @param string $filter   all / public / private.
 * @param int    $page     페이지 (1 이상).
 * @param int    $per_page 30 / 60 / 100.
 * @return array|null 행 목록. 오류이면 null.
 */
function zzalgun_gbook_admin_get_entries( $filter, $page, $per_page ) {
	global $wpdb;

	$table  = zzalgun_gbook_table_name();
	$limit  = (int) $per_page;
	$offset = ( max( 1, (int) $page ) - 1 ) * $limit;
	$rows   = null;

	$show_errors = $wpdb->hide_errors();

	// 제3자 코드가 예외를 던져도 이전 오류 표시 상태를 복원합니다. 예외는 그대로 전파됩니다.
	try {
		// 테이블 이름은 %i(식별자), 상태 조건은 필터별 고정 문자열, 값은 %d로 넣습니다.
		if ( 'public' === $filter ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, content, status, created_at FROM %i WHERE status = 1 ORDER BY id DESC LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );
		} elseif ( 'private' === $filter ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, content, status, created_at FROM %i WHERE status = 0 ORDER BY id DESC LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, content, status, created_at FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );
		}
		$db_error = $wpdb->last_error;
	} finally {
		$wpdb->show_errors( $show_errors );
	}

	if ( '' !== $db_error || ! is_array( $rows ) ) {
		return null;
	}

	return $rows;
}

/**
 * 선택한 ID의 글을 조회합니다 (확인 화면용). ID는 문자열 그대로 CAST(... AS UNSIGNED)로 비교합니다.
 *
 * @param array $ids 검증된 ID 목록 (1~100개).
 * @return array|null 요청 ID에 해당하는 행만 (id 최신순). 오류이면 null.
 */
function zzalgun_gbook_admin_get_entries_by_ids( $ids ) {
	global $wpdb;

	$table        = zzalgun_gbook_table_name();
	$placeholders = implode( ', ', array_fill( 0, count( $ids ), 'CAST(%s AS UNSIGNED)' ) );
	$rows         = null;

	$show_errors = $wpdb->hide_errors();

	try {
		// 자리표시자 목록은 ID 개수만큼의 고정 문자열이며, 값은 모두 prepare()로 넣습니다.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT id, name, content, status, created_at FROM %i WHERE id IN ({$placeholders}) ORDER BY id DESC", array_merge( array( $table ), $ids ) ), ARRAY_A );
		$db_error = $wpdb->last_error;
	} finally {
		$wpdb->show_errors( $show_errors );
	}

	if ( '' !== $db_error || ! is_array( $rows ) ) {
		return null;
	}

	$wanted = array_fill_keys( $ids, true );
	$found  = array();
	foreach ( $rows as $row ) {
		$id = ( is_array( $row ) && isset( $row['id'] ) ) ? (string) $row['id'] : '';
		if ( isset( $wanted[ $id ] ) ) {
			$found[] = $row;
		}
	}

	return $found;
}

/**
 * 게시글 1건의 상태를 조회합니다 (조치 결과 판단용).
 *
 * @param string $id 검증된 ID.
 * @return array { ok: 조회 성공 여부, status: 상태 문자열 또는 null(없음) }
 */
function zzalgun_gbook_admin_get_status( $id ) {
	global $wpdb;

	$table  = zzalgun_gbook_table_name();
	$status = null;

	$show_errors = $wpdb->hide_errors();

	try {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$status   = $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = CAST(%s AS UNSIGNED)', $table, $id ) );
		$db_error = $wpdb->last_error;
	} finally {
		$wpdb->show_errors( $show_errors );
	}

	if ( '' !== $db_error ) {
		return array(
			'ok'     => false,
			'status' => null,
		);
	}

	return array(
		'ok'     => true,
		'status' => null === $status ? null : (string) $status,
	);
}

/**
 * 게시글 1건의 공개 상태를 바꿉니다 (조건부 UPDATE, 확인된 1행만 성공).
 *
 * 공개(publish)는 status 0 → 1, 숨김(hide)은 status 1 → 0으로 바꿉니다. 그 밖의 상태(알 수 없는 값 포함)는 바꾸지 않습니다.
 *
 * @param string $id 검증된 ID.
 * @param string $op publish / hide.
 * @return string ok / skip / missing / fail
 */
function zzalgun_gbook_admin_change_status( $id, $op ) {
	global $wpdb;

	$table = zzalgun_gbook_table_name();
	$from  = ( 'publish' === $op ) ? 0 : 1;
	$to    = ( 'publish' === $op ) ? 1 : 0;

	$show_errors = $wpdb->hide_errors();

	try {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$affected = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %d WHERE id = CAST(%s AS UNSIGNED) AND status = %d', $table, $to, $id, $from ) );
		$db_error = $wpdb->last_error;
	} finally {
		$wpdb->show_errors( $show_errors );
	}

	if ( '' !== $db_error || false === $affected ) {
		return 'fail';
	}
	if ( 1 === $affected ) {
		return 'ok';
	}
	if ( 0 !== $affected ) {
		return 'fail';
	}

	// 바뀐 행이 없으면 확인 시점의 상태로 구분합니다. 그 사이 다른 요청이 바꿨을 수 있습니다 (B.14.7).
	$check = zzalgun_gbook_admin_get_status( $id );
	if ( ! $check['ok'] ) {
		return 'fail';
	}

	return null === $check['status'] ? 'missing' : 'skip';
}

/**
 * 게시글 1건을 영구 삭제합니다 (확인된 1행만 성공). 공개·비공개 모두 대상입니다 (B.14.13).
 *
 * @param string $id 검증된 ID.
 * @return string ok / missing / fail
 */
function zzalgun_gbook_admin_delete_entry( $id ) {
	global $wpdb;

	$table = zzalgun_gbook_table_name();

	$show_errors = $wpdb->hide_errors();

	try {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$affected = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = CAST(%s AS UNSIGNED)', $table, $id ) );
		$db_error = $wpdb->last_error;
	} finally {
		$wpdb->show_errors( $show_errors );
	}

	if ( '' !== $db_error || false === $affected ) {
		return 'fail';
	}
	if ( 1 === $affected ) {
		return 'ok';
	}

	return 0 === $affected ? 'missing' : 'fail';
}

/**
 * 개별·일괄 조치 최종 POST (admin-post.php?action=zzalgun_gbook_apply).
 *
 * POST 전용, manage_options, 작업 종류와 정확한 ID 집합에 묶인 nonce, 1~100개 ID 재검증, 행별 처리, PRG.
 *
 * @return void
 */
function zzalgun_gbook_admin_handle_apply() {
	if ( ! zzalgun_gbook_admin_is_post() ) {
		wp_die( esc_html__( 'This action requires a POST request. Nothing was changed.', 'zzalgun-guestbook' ), esc_html__( 'Request not allowed', 'zzalgun-guestbook' ), array( 'response' => 405 ) );
	}

	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to manage guestbook entries.', 'zzalgun-guestbook' ), esc_html__( 'Permission denied', 'zzalgun-guestbook' ), array( 'response' => 403 ) );
	}

	$filter   = zzalgun_gbook_admin_filter_from( zzalgun_gbook_admin_posted( ZZALGUN_GBOOK_FILTER_PARAM ) );
	$page     = zzalgun_gbook_admin_page_from( zzalgun_gbook_admin_posted( 'paged' ) );
	$per_page = zzalgun_gbook_admin_per_page_from( zzalgun_gbook_admin_posted( ZZALGUN_GBOOK_PER_PAGE_PARAM ) );
	$op       = zzalgun_gbook_admin_posted( 'zzalgun_gbook_op' );
	$ids      = zzalgun_gbook_admin_id_list_from( zzalgun_gbook_admin_posted_list( 'zzalgun_gbook_ids' ) );

	if ( ! in_array( $op, zzalgun_gbook_admin_ops(), true ) || null === $ids ) {
		zzalgun_gbook_admin_redirect( zzalgun_gbook_admin_list_url( $filter, $page, $per_page, array( ZZALGUN_GBOOK_RESULT_PARAM => 'invalid_id' ) ) );
	}

	if ( ! wp_verify_nonce( sanitize_text_field( zzalgun_gbook_admin_posted( '_wpnonce' ) ), zzalgun_gbook_admin_apply_nonce_action( $op, $ids ) ) ) {
		wp_die( esc_html__( 'The request has expired or is not valid. Nothing was changed.', 'zzalgun-guestbook' ), esc_html__( 'Request not allowed', 'zzalgun-guestbook' ), array( 'response' => 403 ) );
	}

	$counts = array(
		'ok'      => 0,
		'skip'    => 0,
		'missing' => 0,
		'fail'    => 0,
	);

	foreach ( $ids as $id ) {
		$result = ( 'delete' === $op ) ? zzalgun_gbook_admin_delete_entry( $id ) : zzalgun_gbook_admin_change_status( $id, $op );
		++$counts[ $result ];
	}

	// 실제로 바뀐 글이 있을 때만 방명록·최근 방명록 화면의 캐시 무효화 신호를 보냅니다 (GBOOK-37, GBOOK-40).
	if ( $counts['ok'] > 0 ) {
		zzalgun_gbook_clean_page_caches();
	}

	zzalgun_gbook_admin_redirect(
		zzalgun_gbook_admin_list_url(
			$filter,
			$page,
			$per_page,
			array(
				ZZALGUN_GBOOK_DONE_PARAM  => $op,
				'zzalgun_gbook_n_ok'      => $counts['ok'],
				'zzalgun_gbook_n_skip'    => $counts['skip'],
				'zzalgun_gbook_n_missing' => $counts['missing'],
				'zzalgun_gbook_n_fail'    => $counts['fail'],
			)
		)
	);
}

/**
 * 확인 화면 상태를 저장하거나 돌려줍니다 (load 단계에서 검증한 결과를 화면 출력에 넘김).
 *
 * @param array|null $set 저장할 값. null이면 읽기만 합니다.
 * @return array|null
 */
function zzalgun_gbook_admin_confirm_state( $set = null ) {
	static $state = null;

	if ( null !== $set ) {
		$state = $set;
	}

	return $state;
}

/**
 * Guestbook 화면 load 단계 (출력 전). 권한을 확인하고, 확인 화면 POST의 nonce·작업·ID를 검증합니다.
 *
 * 확인 화면은 DB를 바꾸지 않습니다 (B.14.6). nonce 오류는 403입니다.
 * 개별 버튼(zzalgun_gbook_single = "작업:ID")이 있으면 그 1건만, 없으면 일괄 작업과 선택 체크박스를 씁니다.
 *
 * @return void
 */
function zzalgun_gbook_admin_load_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'zzalgun-guestbook' ), '', array( 'response' => 403 ) );
	}

	if ( ! zzalgun_gbook_admin_is_post() ) {
		return;
	}

	if ( 'confirm' !== zzalgun_gbook_admin_posted( 'zzalgun_gbook_view' ) ) {
		wp_die( esc_html__( 'The request is not valid. Nothing was changed.', 'zzalgun-guestbook' ), esc_html__( 'Request not allowed', 'zzalgun-guestbook' ), array( 'response' => 400 ) );
	}

	if ( ! wp_verify_nonce( sanitize_text_field( zzalgun_gbook_admin_posted( '_wpnonce' ) ), 'zzalgun_gbook_confirm' ) ) {
		wp_die( esc_html__( 'The request has expired or is not valid. Nothing was changed.', 'zzalgun-guestbook' ), esc_html__( 'Request not allowed', 'zzalgun-guestbook' ), array( 'response' => 403 ) );
	}

	$filter   = zzalgun_gbook_admin_filter_from( zzalgun_gbook_admin_posted( ZZALGUN_GBOOK_FILTER_PARAM ) );
	$page     = zzalgun_gbook_admin_page_from( zzalgun_gbook_admin_posted( 'paged' ) );
	$per_page = zzalgun_gbook_admin_per_page_from( zzalgun_gbook_admin_posted( ZZALGUN_GBOOK_PER_PAGE_PARAM ) );
	$single   = zzalgun_gbook_admin_posted( 'zzalgun_gbook_single' );

	if ( '' !== $single ) {
		if ( 1 !== preg_match( '/\A(publish|hide|delete):([1-9][0-9]{0,19})\z/', $single, $match ) ) {
			zzalgun_gbook_admin_redirect( zzalgun_gbook_admin_list_url( $filter, $page, $per_page, array( ZZALGUN_GBOOK_RESULT_PARAM => 'invalid_id' ) ) );
		}
		$op  = $match[1];
		$ids = zzalgun_gbook_admin_id_list_from( array( $match[2] ) );
	} else {
		$op     = zzalgun_gbook_admin_posted( 'zzalgun_gbook_bulk_action' );
		$posted = zzalgun_gbook_admin_posted_list( 'zzalgun_gbook_ids' );
		if ( ! in_array( $op, zzalgun_gbook_admin_ops(), true ) || array() === $posted ) {
			zzalgun_gbook_admin_redirect( zzalgun_gbook_admin_list_url( $filter, $page, $per_page, array( ZZALGUN_GBOOK_RESULT_PARAM => 'nothing_selected' ) ) );
		}
		$ids = zzalgun_gbook_admin_id_list_from( $posted );
	}

	if ( null === $ids ) {
		zzalgun_gbook_admin_redirect( zzalgun_gbook_admin_list_url( $filter, $page, $per_page, array( ZZALGUN_GBOOK_RESULT_PARAM => 'invalid_id' ) ) );
	}

	$rows  = zzalgun_gbook_admin_get_entries_by_ids( $ids );
	$state = array(
		'op'       => $op,
		'filter'   => $filter,
		'page'     => $page,
		'per_page' => $per_page,
		'status'   => 'error',
		'entries'  => array(),
		'ids'      => array(),
		'missing'  => 0,
	);

	if ( null !== $rows ) {
		$found = array();
		foreach ( $rows as $row ) {
			$found[] = (string) $row['id'];
		}
		usort( $found, 'zzalgun_gbook_admin_compare_ids' );

		$state['status']  = array() === $found ? 'none' : 'found';
		$state['entries'] = $rows;
		$state['ids']     = $found;
		$state['missing'] = count( $ids ) - count( $found );
	}

	zzalgun_gbook_admin_confirm_state( $state );
}

/**
 * 작성 시각(UTC)을 사이트 시간대 YYYY-MM-DD HH:mm으로 바꿉니다 (B.14.2). 잘못된 값은 null입니다.
 *
 * @param mixed $created_at UTC DATETIME.
 * @return array|null array( 'display' => 사이트 시간대 표시값, 'iso' => ISO 8601 UTC ).
 */
function zzalgun_gbook_admin_format_date( $created_at ) {
	if ( ! is_string( $created_at ) || 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $created_at ) ) {
		return null;
	}

	$datetime = date_create_immutable_from_format( 'Y-m-d H:i:s', $created_at, new DateTimeZone( 'UTC' ) );

	if ( false === $datetime || $datetime->format( 'Y-m-d H:i:s' ) !== $created_at ) {
		return null;
	}

	return array(
		'display' => (string) wp_date( zzalgun_gbook_admin_date_display_format(), $datetime->getTimestamp() ),
		'iso'     => $datetime->format( 'Y-m-d\TH:i:s\Z' ),
	);
}

/**
 * 관리자 목록의 작성일 형식 (v1.1.0 날짜 형식 설정). 시각(24시간 HH:mm)은 항상 붙입니다.
 *
 * - 'wp'(기본값, 업그레이드 사이트 포함): 이전과 같은 YYYY-MM-DD HH:mm.
 * - 월.일(m.d): 관리자 목록은 여러 해의 글을 다루므로 연도를 함께 표시합니다 (Y.m.d HH:mm).
 * - 그 밖의 선택: 선택한 날짜 형식 + HH:mm.
 *
 * @return string PHP 날짜 형식.
 */
function zzalgun_gbook_admin_date_display_format() {
	$key = zzalgun_gbook_get_date_format_key();

	if ( 'wp' === $key ) {
		return 'Y-m-d H:i';
	}
	if ( 'md_dot' === $key ) {
		return 'Y.m.d H:i';
	}

	return ZZALGUN_GBOOK_DATE_FORMATS[ $key ] . ' H:i';
}

/**
 * 날짜 형식 선택지의 표시 이름: 오늘 날짜를 사이트 시간대로 보여 줍니다 (ZZALGUN Bulletin Board와 같은 방식).
 *
 * @return array 키 => 표시 이름.
 */
function zzalgun_gbook_admin_date_format_labels() {
	$labels = array();
	foreach ( ZZALGUN_GBOOK_DATE_FORMATS as $key => $format ) {
		$sample = (string) wp_date( '' === $format ? (string) get_option( 'date_format' ) : $format );
		/* translators: %s: today's date in the site's WordPress date format. */
		$labels[ $key ] = 'wp' === $key ? sprintf( __( 'WordPress date format (%s)', 'zzalgun-guestbook' ), $sample ) : $sample;
	}

	return $labels;
}

/**
 * 작성일 HTML (이스케이프 완료). 잘못된 값은 "-"입니다.
 *
 * @param mixed $created_at UTC DATETIME.
 * @return string
 */
function zzalgun_gbook_admin_date_html( $created_at ) {
	$date = zzalgun_gbook_admin_format_date( $created_at );

	if ( null === $date ) {
		return '-';
	}

	return '<time class="zzalgun-gbook-admin-date" datetime="' . esc_attr( $date['iso'] ) . '">' . esc_html( $date['display'] ) . '</time>';
}

/**
 * 상태 표시 이름.
 *
 * @param mixed $status 상태 값.
 * @return string
 */
function zzalgun_gbook_admin_status_label( $status ) {
	$status = (string) $status;

	if ( '1' === $status ) {
		return __( 'Public', 'zzalgun-guestbook' );
	}
	if ( '0' === $status ) {
		return __( 'Private', 'zzalgun-guestbook' );
	}

	return __( 'Unknown', 'zzalgun-guestbook' );
}

/**
 * 상태 배지 HTML (이스케이프 완료). 색만이 아니라 글자로도 상태를 구분합니다.
 *
 * @param mixed $status 상태 값.
 * @return string
 */
function zzalgun_gbook_admin_status_badge( $status ) {
	$status = (string) $status;
	$kind   = ( '1' === $status ) ? 'public' : ( ( '0' === $status ) ? 'private' : 'unknown' );

	return '<span class="zzalgun-gbook-admin-badge zzalgun-gbook-admin-badge-' . esc_attr( $kind ) . '">' . esc_html( zzalgun_gbook_admin_status_label( $status ) ) . '</span>';
}

/**
 * Guestbook 관리자 화면 (방명록 관리 탭 / 환경 설정 탭).
 *
 * @return void
 */
function zzalgun_gbook_admin_render_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to access this page.', 'zzalgun-guestbook' ), '', array( 'response' => 403 ) );
	}

	$tab = zzalgun_gbook_admin_tab();

	echo '<div class="wrap zzalgun-gbook-admin">';
	echo '<div class="zzalgun-gbook-admin-header">';
	echo '<h1>ZZALGUN Guestbook</h1>';
	/* translators: %s: plugin version number. */
	echo '<span class="zzalgun-gbook-admin-version">' . esc_html( sprintf( __( 'Version %s', 'zzalgun-guestbook' ), ZZALGUN_GBOOK_VERSION ) ) . '</span>';
	echo '</div>';
	if ( 'settings' === $tab ) {
		echo '<p class="zzalgun-gbook-admin-description">' . esc_html__( 'Choose how the guestbook is shown to visitors, how new messages are published and what happens to the data when the plugin is deleted.', 'zzalgun-guestbook' ) . '</p>';
	} elseif ( 'guide' === $tab ) {
		echo '<p class="zzalgun-gbook-admin-description">' . esc_html__( 'How to set up and use ZZALGUN Guestbook. This guide is part of the plugin, so it works without an internet connection.', 'zzalgun-guestbook' ) . '</p>';
	} else {
		echo '<p class="zzalgun-gbook-admin-description">' . esc_html__( 'Review messages left by visitors. You can make entries public or private, or delete them permanently, one at a time or in bulk.', 'zzalgun-guestbook' ) . '</p>';
	}
	// WordPress 관리자 알림이 이 위치 아래에 표시되도록 합니다.
	echo '<hr class="wp-header-end">';

	echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Guestbook sections', 'zzalgun-guestbook' ) . '">';
	echo '<a href="' . esc_url( zzalgun_gbook_admin_url() ) . '" class="nav-tab' . ( 'entries' === $tab ? ' nav-tab-active" aria-current="page' : '' ) . '">' . esc_html__( 'Entries', 'zzalgun-guestbook' ) . '</a>';
	echo '<a href="' . esc_url( zzalgun_gbook_admin_url( array( 'tab' => 'settings' ) ) ) . '" class="nav-tab' . ( 'settings' === $tab ? ' nav-tab-active" aria-current="page' : '' ) . '">' . esc_html__( 'Settings', 'zzalgun-guestbook' ) . '</a>';
	echo '<a href="' . esc_url( zzalgun_gbook_admin_url( array( 'tab' => 'guide' ) ) ) . '" class="nav-tab' . ( 'guide' === $tab ? ' nav-tab-active" aria-current="page' : '' ) . '">' . esc_html__( 'User Guide', 'zzalgun-guestbook' ) . '</a>';
	echo '</nav>';

	if ( 'settings' === $tab ) {
		zzalgun_gbook_admin_render_settings();
	} elseif ( 'guide' === $tab ) {
		zzalgun_gbook_admin_render_guide();
	} elseif ( null !== zzalgun_gbook_admin_confirm_state() ) {
		zzalgun_gbook_admin_render_confirm( zzalgun_gbook_admin_confirm_state() );
	} else {
		zzalgun_gbook_admin_render_list();
	}

	zzalgun_gbook_admin_render_footer();

	echo '</div>';
}

/**
 * 방명록 관리 목록. 필터·표시 개수·페이지 이동은 읽기 전용 GET이며, 조치는 같은 화면의 확인 단계로 POST합니다.
 *
 * @return void
 */
function zzalgun_gbook_admin_render_list() {
	$filter   = zzalgun_gbook_admin_filter_from( zzalgun_gbook_admin_query( ZZALGUN_GBOOK_FILTER_PARAM ) );
	$per_page = zzalgun_gbook_admin_per_page_from( zzalgun_gbook_admin_query( ZZALGUN_GBOOK_PER_PAGE_PARAM ) );
	$page     = zzalgun_gbook_admin_page_from( zzalgun_gbook_admin_query( 'paged' ) );

	zzalgun_gbook_admin_render_result_notice();

	// 승인 후 게시 모드 안내 (v1.1.0): 승인 대기 글은 비공개 글과 같은 상태입니다.
	if ( 'approval' === zzalgun_gbook_get_publish_mode() ) {
		echo '<div class="notice notice-info inline zzalgun-gbook-admin-approval"><p>';
		echo esc_html__( 'Publish after review is on. New messages are saved as private entries and are shown to visitors only after you make them public.', 'zzalgun-guestbook' ) . ' ';
		echo '<a href="' . esc_url( zzalgun_gbook_admin_list_url( 'private', 1, $per_page ) ) . '">' . esc_html__( 'Show private entries, including messages waiting for review', 'zzalgun-guestbook' ) . '</a>';
		echo '</p></div>';
	}

	$filters = array(
		'all'     => __( 'All', 'zzalgun-guestbook' ),
		'public'  => __( 'Public', 'zzalgun-guestbook' ),
		'private' => __( 'Private', 'zzalgun-guestbook' ),
	);

	echo '<div class="zzalgun-gbook-admin-card">';
	echo '<ul class="subsubsub">';
	$links = array();
	foreach ( $filters as $key => $label ) {
		$current = ( $key === $filter );
		$links[] = '<li><a href="' . esc_url( zzalgun_gbook_admin_list_url( $key, 1, $per_page ) ) . '"' . ( $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
	}
	echo implode( ' | </li>', $links ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 각 항목은 위에서 이스케이프했습니다.
	echo '</ul>';

	$total = zzalgun_gbook_admin_count_entries( $filter );
	$rows  = null;

	if ( null !== $total ) {
		$total_pages = max( 1, (int) ceil( $total / $per_page ) );
		// 범위를 넘는 페이지(삭제 후 비게 된 마지막 페이지 포함)는 실제 마지막 페이지로 보여 줍니다.
		$page = min( $page, $total_pages );
		$rows = zzalgun_gbook_admin_get_entries( $filter, $page, $per_page );
	}

	if ( null === $total || null === $rows ) {
		zzalgun_gbook_admin_notice( 'error', __( 'The entries could not be loaded. Please try again later.', 'zzalgun-guestbook' ) );
		echo '</div>';
		return;
	}

	zzalgun_gbook_admin_render_toolbar( $filter, $per_page, array() !== $rows );

	if ( array() === $rows ) {
		if ( 'public' === $filter ) {
			echo '<p class="zzalgun-gbook-admin-empty">' . esc_html__( 'There are no public entries.', 'zzalgun-guestbook' ) . '</p>';
		} elseif ( 'private' === $filter ) {
			echo '<p class="zzalgun-gbook-admin-empty">' . esc_html__( 'There are no private entries.', 'zzalgun-guestbook' ) . '</p>';
		} else {
			echo '<p class="zzalgun-gbook-admin-empty">' . esc_html__( 'There are no guestbook entries yet.', 'zzalgun-guestbook' ) . '</p>';
		}
		echo '</div>';
		return;
	}

	$label_id      = __( 'ID', 'zzalgun-guestbook' );
	$label_entry   = __( 'Author and message', 'zzalgun-guestbook' );
	$label_date    = __( 'Date', 'zzalgun-guestbook' );
	$label_status  = __( 'Status', 'zzalgun-guestbook' );
	$label_actions = __( 'Actions', 'zzalgun-guestbook' );

	echo '<form id="zzalgun-gbook-bulk-form" method="post" action="' . esc_url( zzalgun_gbook_admin_url() ) . '" data-max="' . esc_attr( (string) ZZALGUN_GBOOK_BULK_MAX ) . '">';
	echo '<input type="hidden" name="zzalgun_gbook_view" value="confirm">';
	echo '<input type="hidden" name="' . esc_attr( ZZALGUN_GBOOK_FILTER_PARAM ) . '" value="' . esc_attr( $filter ) . '">';
	echo '<input type="hidden" name="' . esc_attr( ZZALGUN_GBOOK_PER_PAGE_PARAM ) . '" value="' . esc_attr( (string) $per_page ) . '">';
	echo '<input type="hidden" name="paged" value="' . esc_attr( (string) $page ) . '">';
	echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'zzalgun_gbook_confirm' ) ) . '">';

	echo '<p class="zzalgun-gbook-admin-mobile-select"><input type="checkbox" class="zzalgun-gbook-admin-check-all" id="zzalgun-gbook-check-all-mobile" autocomplete="off"> <label for="zzalgun-gbook-check-all-mobile">' . esc_html__( 'Select all entries on this page', 'zzalgun-guestbook' ) . '</label></p>';

	echo '<table class="widefat striped zzalgun-gbook-admin-table">';
	echo '<thead><tr>';
	echo '<td class="check-column"><input type="checkbox" class="zzalgun-gbook-admin-check-all" id="zzalgun-gbook-check-all" autocomplete="off"><label class="screen-reader-text" for="zzalgun-gbook-check-all">' . esc_html__( 'Select all entries on this page', 'zzalgun-guestbook' ) . '</label></td>';
	echo '<th scope="col" class="column-id">' . esc_html( $label_id ) . '</th>';
	echo '<th scope="col" class="column-entry">' . esc_html( $label_entry ) . '</th>';
	echo '<th scope="col" class="column-date">' . esc_html( $label_date ) . '</th>';
	echo '<th scope="col" class="column-status">' . esc_html( $label_status ) . '</th>';
	echo '<th scope="col" class="column-actions">' . esc_html( $label_actions ) . '</th>';
	echo '</tr></thead><tbody>';

	foreach ( $rows as $entry ) {
		$id     = zzalgun_gbook_admin_id_from( isset( $entry['id'] ) ? (string) $entry['id'] : '' );
		$status = isset( $entry['status'] ) ? (string) $entry['status'] : '';

		echo '<tr>';
		echo '<th scope="row" class="check-column">';
		if ( '' !== $id ) {
			echo '<input type="checkbox" class="zzalgun-gbook-admin-check" id="' . esc_attr( 'zzalgun-gbook-check-' . $id ) . '" name="zzalgun_gbook_ids[]" value="' . esc_attr( $id ) . '" autocomplete="off">';
			/* translators: %s: entry ID. */
			echo '<label class="screen-reader-text" for="' . esc_attr( 'zzalgun-gbook-check-' . $id ) . '">' . esc_html( sprintf( __( 'Select entry %s', 'zzalgun-guestbook' ), $id ) ) . '</label>';
		}
		echo '</th>';
		echo '<td class="column-id" data-label="' . esc_attr( $label_id ) . '">' . esc_html( $id ) . '</td>';
		echo '<td class="column-entry" data-label="' . esc_attr( $label_entry ) . '">';
		echo '<p class="zzalgun-gbook-admin-name">' . esc_html( isset( $entry['name'] ) ? (string) $entry['name'] : '' ) . '</p>';
		echo '<p class="zzalgun-gbook-admin-content">' . nl2br( esc_html( isset( $entry['content'] ) ? (string) $entry['content'] : '' ) ) . '</p>';
		echo '</td>';
		// 날짜·배지 HTML은 helper에서 이스케이프를 마쳤습니다.
		echo '<td class="column-date" data-label="' . esc_attr( $label_date ) . '">' . zzalgun_gbook_admin_date_html( isset( $entry['created_at'] ) ? $entry['created_at'] : '' ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<td class="column-status" data-label="' . esc_attr( $label_status ) . '">' . zzalgun_gbook_admin_status_badge( $status ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<td class="column-actions" data-label="' . esc_attr( $label_actions ) . '"><div class="zzalgun-gbook-admin-actions">';
		if ( '' !== $id ) {
			if ( '0' === $status ) {
				zzalgun_gbook_admin_render_single_button( 'publish', $id );
			} elseif ( '1' === $status ) {
				zzalgun_gbook_admin_render_single_button( 'hide', $id );
			}
			zzalgun_gbook_admin_render_single_button( 'delete', $id );
		}
		echo '</div></td>';
		echo '</tr>';
	}

	echo '</tbody></table>';
	echo '</form>';

	zzalgun_gbook_admin_render_pagination( $filter, $page, $per_page, $total_pages, $total );

	echo '</div>';
}

/**
 * 목록 상단 도구 막대: 일괄 작업·적용·선택 건수(일괄 폼과 form 속성으로 연결), 표시 개수(별도 GET 폼).
 *
 * @param string $filter    현재 필터.
 * @param int    $per_page  현재 표시 개수.
 * @param bool   $has_rows  현재 페이지에 글이 있는지.
 * @return void
 */
function zzalgun_gbook_admin_render_toolbar( $filter, $per_page, $has_rows ) {
	echo '<div class="zzalgun-gbook-admin-toolbar">';

	echo '<div class="zzalgun-gbook-admin-bulk">';
	if ( $has_rows ) {
		echo '<label class="screen-reader-text" for="zzalgun-gbook-bulk-action">' . esc_html__( 'Select bulk action', 'zzalgun-guestbook' ) . '</label>';
		echo '<select id="zzalgun-gbook-bulk-action" name="zzalgun_gbook_bulk_action" form="zzalgun-gbook-bulk-form">';
		echo '<option value="">' . esc_html__( 'Bulk actions', 'zzalgun-guestbook' ) . '</option>';
		foreach ( zzalgun_gbook_admin_ops() as $op ) {
			echo '<option value="' . esc_attr( $op ) . '">' . esc_html( zzalgun_gbook_admin_op_label( $op ) ) . '</option>';
		}
		echo '</select>';
		echo '<button type="submit" class="button" form="zzalgun-gbook-bulk-form" name="zzalgun_gbook_apply_bulk" value="1">' . esc_html__( 'Apply', 'zzalgun-guestbook' ) . '</button>';
		/* translators: %s: number of selected entries. */
		$template = __( '%s selected', 'zzalgun-guestbook' );
		echo '<span id="zzalgun-gbook-selected-count" class="zzalgun-gbook-admin-selected" aria-live="polite" data-template="' . esc_attr( $template ) . '">' . esc_html( sprintf( $template, '0' ) ) . '</span>';
		echo '<span id="zzalgun-gbook-bulk-message" class="zzalgun-gbook-admin-bulk-message" role="status" data-message="' . esc_attr__( 'Select at least one entry and an action.', 'zzalgun-guestbook' ) . '"></span>';
	}
	echo '</div>';

	echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="zzalgun-gbook-admin-per-page">';
	echo '<input type="hidden" name="page" value="' . esc_attr( ZZALGUN_GBOOK_ADMIN_SLUG ) . '">';
	if ( 'all' !== $filter ) {
		echo '<input type="hidden" name="' . esc_attr( ZZALGUN_GBOOK_FILTER_PARAM ) . '" value="' . esc_attr( $filter ) . '">';
	}
	echo '<label for="zzalgun-gbook-admin-per-page">' . esc_html__( 'Entries per page', 'zzalgun-guestbook' ) . '</label>';
	echo '<select id="zzalgun-gbook-admin-per-page" name="' . esc_attr( ZZALGUN_GBOOK_PER_PAGE_PARAM ) . '">';
	foreach ( array( 30, 60, 100 ) as $option ) {
		/* translators: %s: number of entries per page. */
		echo '<option value="' . esc_attr( (string) $option ) . '"' . selected( $per_page, $option, false ) . '>' . esc_html( sprintf( __( '%s per page', 'zzalgun-guestbook' ), number_format_i18n( $option ) ) ) . '</option>';
	}
	echo '</select>';
	echo '<button type="submit" class="button">' . esc_html__( 'Apply', 'zzalgun-guestbook' ) . '</button>';
	echo '</form>';

	echo '</div>';
}

/**
 * 행의 개별 조치 버튼. 일괄 폼과 같은 확인 단계로 제출하며, 값은 "작업:ID"입니다 (DB 변경 없음).
 *
 * @param string $op publish / hide / delete.
 * @param string $id 검증된 ID.
 * @return void
 */
function zzalgun_gbook_admin_render_single_button( $op, $id ) {
	$class = ( 'delete' === $op ) ? 'button zzalgun-gbook-admin-danger' : 'button';

	echo '<button type="submit" class="' . esc_attr( $class ) . '" name="zzalgun_gbook_single" value="' . esc_attr( $op . ':' . $id ) . '">' . esc_html( zzalgun_gbook_admin_op_label( $op ) ) . '</button>';
}

/**
 * 숫자형 페이지네이션: 처음 · 이전 · 번호(현재 주변 ±2, 처음·마지막, 생략 기호) · 다음 · 마지막.
 *
 * @param string $filter      현재 필터.
 * @param int    $page        현재 페이지.
 * @param int    $per_page    표시 개수.
 * @param int    $total_pages 전체 페이지 수.
 * @param int    $total       전체 글 수.
 * @return void
 */
function zzalgun_gbook_admin_render_pagination( $filter, $page, $per_page, $total_pages, $total ) {
	echo '<nav class="zzalgun-gbook-admin-pagination" aria-label="' . esc_attr__( 'Entries pagination', 'zzalgun-guestbook' ) . '">';
	/* translators: 1: total number of entries, 2: current page number, 3: total number of pages. */
	echo '<span class="zzalgun-gbook-admin-pagination-info">' . esc_html( sprintf( __( '%1$s entries · page %2$s of %3$s', 'zzalgun-guestbook' ), number_format_i18n( $total ), number_format_i18n( $page ), number_format_i18n( $total_pages ) ) ) . '</span>';

	if ( $total_pages > 1 ) {
		echo '<span class="zzalgun-gbook-admin-pages">';

		zzalgun_gbook_admin_render_page_link( $page > 1 ? zzalgun_gbook_admin_list_url( $filter, 1, $per_page ) : '', '&laquo;', __( 'First page', 'zzalgun-guestbook' ) );
		zzalgun_gbook_admin_render_page_link( $page > 1 ? zzalgun_gbook_admin_list_url( $filter, $page - 1, $per_page ) : '', '&lsaquo;', __( 'Previous page', 'zzalgun-guestbook' ) );

		$numbers = array( 1, $total_pages );
		for ( $i = $page - 2; $i <= $page + 2; $i++ ) {
			if ( $i >= 1 && $i <= $total_pages ) {
				$numbers[] = $i;
			}
		}
		$numbers = array_values( array_unique( $numbers ) );
		sort( $numbers );

		$previous = 0;
		foreach ( $numbers as $number ) {
			if ( $number - $previous > 1 ) {
				echo '<span class="zzalgun-gbook-admin-ellipsis" aria-hidden="true">&hellip;</span>';
			}
			/* translators: %s: page number. */
			$label = sprintf( __( 'Page %s', 'zzalgun-guestbook' ), number_format_i18n( $number ) );
			if ( $number === $page ) {
				echo '<span class="button button-primary" aria-current="page" aria-label="' . esc_attr( $label ) . '">' . esc_html( number_format_i18n( $number ) ) . '</span>';
			} else {
				echo '<a class="button" href="' . esc_url( zzalgun_gbook_admin_list_url( $filter, $number, $per_page ) ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_html( number_format_i18n( $number ) ) . '</a>';
			}
			$previous = $number;
		}

		zzalgun_gbook_admin_render_page_link( $page < $total_pages ? zzalgun_gbook_admin_list_url( $filter, $page + 1, $per_page ) : '', '&rsaquo;', __( 'Next page', 'zzalgun-guestbook' ) );
		zzalgun_gbook_admin_render_page_link( $page < $total_pages ? zzalgun_gbook_admin_list_url( $filter, $total_pages, $per_page ) : '', '&raquo;', __( 'Last page', 'zzalgun-guestbook' ) );

		echo '</span>';
	}

	echo '</nav>';
}

/**
 * 페이지 이동 버튼 하나. URL이 없으면 비활성 표시만 합니다.
 *
 * @param string $url    이동 URL (빈 문자열이면 비활성).
 * @param string $symbol 화살표 HTML 엔터티 (고정 값).
 * @param string $label  접근성 이름.
 * @return void
 */
function zzalgun_gbook_admin_render_page_link( $url, $symbol, $label ) {
	$symbol = in_array( $symbol, array( '&laquo;', '&lsaquo;', '&rsaquo;', '&raquo;' ), true ) ? $symbol : '';

	if ( '' === $url ) {
		echo '<span class="button disabled" aria-hidden="true">' . $symbol . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 고정 엔터티 화이트리스트.
		return;
	}

	echo '<a class="button" href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $label ) . '">' . $symbol . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 고정 엔터티 화이트리스트.
}

/**
 * 조치 확인 화면 (서버 측 확인 단계, B.14.6). 이 화면은 DB를 바꾸지 않습니다.
 *
 * 최종 폼에는 확인 시점에 찾은 정확한 ID 집합과 그 집합·작업 종류에 묶인 nonce만 담습니다.
 *
 * @param array $state load 단계에서 검증한 상태.
 * @return void
 */
function zzalgun_gbook_admin_render_confirm( $state ) {
	$back_url = zzalgun_gbook_admin_list_url( $state['filter'], $state['page'], $state['per_page'] );
	$back     = '<a href="' . esc_url( $back_url ) . '">' . esc_html__( 'Back to the list', 'zzalgun-guestbook' ) . '</a>';
	$op       = $state['op'];

	echo '<div class="zzalgun-gbook-admin-card zzalgun-gbook-admin-confirm">';

	if ( 'error' === $state['status'] ) {
		zzalgun_gbook_admin_notice( 'error', __( 'The selected entries could not be loaded. Nothing was changed.', 'zzalgun-guestbook' ) );
		echo '<p>' . $back . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 위에서 이스케이프했습니다.
		return;
	}
	if ( 'none' === $state['status'] ) {
		zzalgun_gbook_admin_notice( 'warning', __( 'None of the selected entries were found. Nothing was changed.', 'zzalgun-guestbook' ) );
		echo '<p>' . $back . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 위에서 이스케이프했습니다.
		return;
	}

	$count = number_format_i18n( count( $state['ids'] ) );

	if ( 'publish' === $op ) {
		/* translators: %s: number of selected entries. */
		echo '<h2>' . esc_html( sprintf( __( 'Make %s selected entries public?', 'zzalgun-guestbook' ), $count ) ) . '</h2>';
		echo '<p>' . esc_html__( 'Public entries are shown to visitors. Entries that are already public are skipped.', 'zzalgun-guestbook' ) . '</p>';
	} elseif ( 'hide' === $op ) {
		/* translators: %s: number of selected entries. */
		echo '<h2>' . esc_html( sprintf( __( 'Make %s selected entries private?', 'zzalgun-guestbook' ), $count ) ) . '</h2>';
		echo '<p>' . esc_html__( 'Private entries are no longer shown to visitors. Entries that are already private are skipped.', 'zzalgun-guestbook' ) . '</p>';
	} else {
		/* translators: %s: number of selected entries. */
		echo '<h2>' . esc_html( sprintf( __( 'Permanently delete %s selected entries?', 'zzalgun-guestbook' ), $count ) ) . '</h2>';
		echo '<p class="zzalgun-gbook-admin-warning">' . esc_html__( 'This cannot be undone. The selected entries are removed from the database.', 'zzalgun-guestbook' ) . '</p>';
	}

	if ( $state['missing'] > 0 ) {
		/* translators: %s: number of entries. */
		zzalgun_gbook_admin_notice( 'warning', sprintf( __( '%s selected entries were not found and are not included.', 'zzalgun-guestbook' ), number_format_i18n( $state['missing'] ) ) );
	}

	echo '<ul class="zzalgun-gbook-admin-confirm-list">';
	foreach ( $state['entries'] as $entry ) {
		$status = isset( $entry['status'] ) ? (string) $entry['status'] : '';
		$date   = zzalgun_gbook_admin_format_date( isset( $entry['created_at'] ) ? $entry['created_at'] : '' );
		echo '<li>';
		echo '<strong>' . esc_html( isset( $entry['name'] ) ? (string) $entry['name'] : '' ) . '</strong>';
		echo '<span class="zzalgun-gbook-admin-confirm-preview">' . esc_html( zzalgun_gbook_excerpt( isset( $entry['content'] ) ? (string) $entry['content'] : '', 80 ) ) . '</span>';
		/* translators: 1: entry ID, 2: date, 3: status. */
		echo '<p class="zzalgun-gbook-admin-meta">' . esc_html( sprintf( __( 'ID %1$s · %2$s · %3$s', 'zzalgun-guestbook' ), (string) $entry['id'], null !== $date ? $date['display'] : '-', zzalgun_gbook_admin_status_label( $status ) ) ) . '</p>';
		echo '</li>';
	}
	echo '</ul>';

	$class = ( 'delete' === $op ) ? 'button button-primary zzalgun-gbook-admin-danger' : 'button button-primary';

	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="zzalgun-gbook-admin-confirm-actions">';
	echo '<input type="hidden" name="action" value="zzalgun_gbook_apply">';
	echo '<input type="hidden" name="zzalgun_gbook_op" value="' . esc_attr( $op ) . '">';
	foreach ( $state['ids'] as $id ) {
		echo '<input type="hidden" name="zzalgun_gbook_ids[]" value="' . esc_attr( $id ) . '">';
	}
	echo '<input type="hidden" name="' . esc_attr( ZZALGUN_GBOOK_FILTER_PARAM ) . '" value="' . esc_attr( $state['filter'] ) . '">';
	echo '<input type="hidden" name="' . esc_attr( ZZALGUN_GBOOK_PER_PAGE_PARAM ) . '" value="' . esc_attr( (string) $state['per_page'] ) . '">';
	echo '<input type="hidden" name="paged" value="' . esc_attr( (string) $state['page'] ) . '">';
	echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( zzalgun_gbook_admin_apply_nonce_action( $op, $state['ids'] ) ) ) . '">';
	echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( zzalgun_gbook_admin_op_label( $op ) ) . '</button>';
	echo '<a class="button" href="' . esc_url( $back_url ) . '">' . esc_html__( 'Cancel', 'zzalgun-guestbook' ) . '</a>';
	echo '</form>';

	echo '</div>';
}

/**
 * 환경 설정 탭 (B.14.8, v1.1.0 카드 구성).
 *
 * 순서: 기본 설정 · 화면 표시 · 게시 방식 · 기본 스팸 방지(항상 작동, 설명만) · 추가 스팸 방지(Cloudflare Turnstile, 선택) · 데이터 관리.
 * 모든 입력은 JavaScript 없이 작동합니다. JavaScript는 저장하지 않은 변경 안내와 Turnstile 키 입력란 표시만 맡습니다.
 *
 * @return void
 */
function zzalgun_gbook_admin_render_settings() {
	settings_errors();

	$current = zzalgun_gbook_get_per_page();

	echo '<form id="zzalgun-gbook-settings-form" method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '">';
	settings_fields( ZZALGUN_GBOOK_SETTINGS_GROUP );

	echo '<div class="zzalgun-gbook-admin-card">';
	echo '<h2>' . esc_html__( 'Basic settings', 'zzalgun-guestbook' ) . '</h2>';
	echo '<table class="form-table" role="presentation"><tbody><tr>';
	echo '<th scope="row"><label for="zzalgun-gbook-per-page">' . esc_html__( 'Entries per page for visitors', 'zzalgun-guestbook' ) . '</label></th>';
	echo '<td><select id="zzalgun-gbook-per-page" name="' . esc_attr( ZZALGUN_GBOOK_SETTINGS_OPTION . '[per_page]' ) . '" aria-describedby="zzalgun-gbook-per-page-description">';
	foreach ( array( 5, 10, 20 ) as $option ) {
		/* translators: %s: number of entries. */
		echo '<option value="' . esc_attr( (string) $option ) . '"' . selected( $current, $option, false ) . '>' . esc_html( sprintf( __( '%s entries', 'zzalgun-guestbook' ), number_format_i18n( $option ) ) ) . '</option>';
	}
	echo '</select>';
	echo '<p class="description" id="zzalgun-gbook-per-page-description">' . esc_html__( 'How many entries visitors see on each guestbook page. The default is 10.', 'zzalgun-guestbook' ) . '<br>' . esc_html__( 'The admin list shows 30, 60 or 100 entries per page. Choose it at the top of the Entries tab.', 'zzalgun-guestbook' ) . '</p>';
	echo '</td></tr></tbody></table>';
	echo '</div>';

	$flags = array(
		'hide_page_title' => array(
			__( 'Hide page title', 'zzalgun-guestbook' ),
			__( 'Hides the title of the guestbook page itself. Other titles, menus and the site title are not changed. The result depends on the theme.', 'zzalgun-guestbook' ),
		),
		'show_credit'     => array(
			__( 'Show plugin credit', 'zzalgun-guestbook' ),
			__( 'Shows a small "ZZALGUN Guestbook" link below the public guestbook. It stays hidden unless you turn it on.', 'zzalgun-guestbook' ),
		),
	);

	echo '<div class="zzalgun-gbook-admin-card">';
	echo '<h2>' . esc_html__( 'Display', 'zzalgun-guestbook' ) . '</h2>';
	echo '<table class="form-table" role="presentation"><tbody>';

	// 날짜 형식 (v1.1.0). 선택지 이름은 오늘 날짜 예시입니다. JavaScript 없이 저장됩니다.
	$date_key = zzalgun_gbook_get_date_format_key();
	echo '<tr><th scope="row"><label for="zzalgun-gbook-date-format">' . esc_html__( 'Date format', 'zzalgun-guestbook' ) . '</label></th><td>';
	echo '<select id="zzalgun-gbook-date-format" name="' . esc_attr( ZZALGUN_GBOOK_SETTINGS_OPTION . '[date_format]' ) . '" aria-describedby="zzalgun-gbook-date-format-description">';
	foreach ( zzalgun_gbook_admin_date_format_labels() as $key => $label ) {
		echo '<option value="' . esc_attr( $key ) . '"' . selected( $date_key, $key, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select>';
	echo '<p class="description" id="zzalgun-gbook-date-format-description">';
	echo esc_html__( 'Used for the dates on the guestbook, in the Recent Guestbook shortcode and widget, and in the admin list. Dates follow the site time zone, and times are shown as before.', 'zzalgun-guestbook' ) . '<br>';
	echo esc_html__( 'New installations use YYYY.MM.DD, recommended by ZZALGUN. Sites updated from an earlier version keep the WordPress date format (Settings > General) until you choose another one.', 'zzalgun-guestbook' ) . '<br>';
	echo esc_html__( 'The admin list always shows the year and time: with the WordPress date format it keeps YYYY-MM-DD, and MM.DD is shown as YYYY.MM.DD.', 'zzalgun-guestbook' );
	echo '</p></td></tr>';

	foreach ( $flags as $key => $texts ) {
		$field_id = 'zzalgun-gbook-' . str_replace( '_', '-', $key );
		echo '<tr><th scope="row">' . esc_html( $texts[0] ) . '</th><td>';
		echo '<label for="' . esc_attr( $field_id ) . '"><input type="checkbox" id="' . esc_attr( $field_id ) . '" name="' . esc_attr( ZZALGUN_GBOOK_SETTINGS_OPTION . '[' . $key . ']' ) . '" value="1"' . checked( zzalgun_gbook_get_display_flag( $key ), true, false ) . ' aria-describedby="' . esc_attr( $field_id . '-description' ) . '"> ' . esc_html( $texts[0] ) . '</label>';
		echo '<p class="description" id="' . esc_attr( $field_id . '-description' ) . '">' . esc_html( $texts[1] ) . '</p>';
		echo '</td></tr>';
	}
	echo '</tbody></table>';
	echo '</div>';

	zzalgun_gbook_admin_render_publish_card();
	zzalgun_gbook_admin_render_builtin_card();
	zzalgun_gbook_admin_render_turnstile_card();
	zzalgun_gbook_admin_render_data_card();

	// 저장하지 않은 변경 안내 (JavaScript가 있을 때만 표시). 저장된 상태와 구분하기 위한 안내입니다.
	echo '<p id="zzalgun-gbook-unsaved" class="zzalgun-gbook-admin-unsaved" role="status" hidden>' . esc_html__( 'You have unsaved changes. Click Save changes to apply them.', 'zzalgun-guestbook' ) . '</p>';

	submit_button( __( 'Save changes', 'zzalgun-guestbook' ) );
	echo '</form>';
}

/**
 * 라디오 선택 상자 하나 (게시 방식·데이터 관리). label 전체를 누를 수 있고 키보드로 선택할 수 있습니다.
 *
 * @param string $key     설정 키 (publish_mode / delete_data_on_uninstall).
 * @param string $value   값.
 * @param bool   $checked 선택 여부.
 * @param string $title   선택지 이름.
 * @param string $desc    설명.
 * @param string $extra_class 추가 class (고정 값).
 * @return void
 */
function zzalgun_gbook_admin_render_choice( $key, $value, $checked, $title, $desc, $extra_class = '' ) {
	$id = 'zzalgun-gbook-' . str_replace( '_', '-', $key ) . '-' . $value;

	echo '<label class="' . esc_attr( trim( 'zzalgun-gbook-admin-choice ' . $extra_class ) ) . '" for="' . esc_attr( $id ) . '">';
	echo '<input type="radio" id="' . esc_attr( $id ) . '" name="' . esc_attr( ZZALGUN_GBOOK_SETTINGS_OPTION . '[' . $key . ']' ) . '" value="' . esc_attr( $value ) . '"' . checked( $checked, true, false ) . ' aria-describedby="' . esc_attr( $id . '-description' ) . '">';
	echo '<span class="zzalgun-gbook-admin-choice-body">';
	echo '<span class="zzalgun-gbook-admin-choice-title">' . esc_html( $title ) . '</span>';
	echo '<span class="zzalgun-gbook-admin-choice-description" id="' . esc_attr( $id . '-description' ) . '">' . esc_html( $desc ) . '</span>';
	echo '</span></label>';
}

/**
 * 게시 방식 카드 (v1.1.0): 즉시 게시(기본) / 관리자 승인 후 게시.
 *
 * @return void
 */
function zzalgun_gbook_admin_render_publish_card() {
	$approval = 'approval' === zzalgun_gbook_get_publish_mode();

	echo '<div class="zzalgun-gbook-admin-card">';
	echo '<h2 id="zzalgun-gbook-publish-heading">' . esc_html__( 'Publishing', 'zzalgun-guestbook' ) . '</h2>';
	echo '<fieldset class="zzalgun-gbook-admin-choices" aria-labelledby="zzalgun-gbook-publish-heading">';
	zzalgun_gbook_admin_render_choice( 'publish_mode', 'immediate', ! $approval, __( 'Publish right away (default)', 'zzalgun-guestbook' ), __( 'New messages are public as soon as they are posted.', 'zzalgun-guestbook' ) );
	zzalgun_gbook_admin_render_choice( 'publish_mode', 'approval', $approval, __( 'Publish after review', 'zzalgun-guestbook' ), __( 'New messages are saved as private and are shown only after you make them public in the Entries tab.', 'zzalgun-guestbook' ) );
	echo '</fieldset>';
	echo '<ul class="zzalgun-gbook-admin-notes">';
	echo '<li>' . esc_html__( 'This applies only to messages posted after you save. Existing entries keep their current state.', 'zzalgun-guestbook' ) . '</li>';
	echo '<li>' . esc_html__( 'A message waiting for review is a private entry. "Waiting for review" and "private" are the same state: find these messages under the Private filter of the Entries tab and use Make public to show them.', 'zzalgun-guestbook' ) . '</li>';
	echo '<li>' . esc_html__( 'Spam protection works the same way in both modes.', 'zzalgun-guestbook' ) . '</li>';
	echo '</ul>';
	echo '</div>';
}

/**
 * 기본 스팸 방지 카드 (v1.1.0): 항상 작동하는 보호 기능을 실제 구현 그대로 설명합니다. 끄는 설정은 없습니다.
 *
 * @return void
 */
function zzalgun_gbook_admin_render_builtin_card() {
	echo '<div class="zzalgun-gbook-admin-card">';
	echo '<div class="zzalgun-gbook-admin-card-head"><h2>' . esc_html__( 'Built-in spam protection', 'zzalgun-guestbook' ) . '</h2>';
	echo '<span class="zzalgun-gbook-admin-status zzalgun-gbook-admin-status-on">' . esc_html__( 'Always active', 'zzalgun-guestbook' ) . '</span></div>';
	echo '<p>' . esc_html__( 'These checks run on every message with no setup. They reduce automated spam but cannot block all of it.', 'zzalgun-guestbook' ) . '</p>';
	echo '<ul class="zzalgun-gbook-admin-notes">';
	echo '<li>' . esc_html__( 'Hidden trap field: a submission that fills in a field people cannot see is refused.', 'zzalgun-guestbook' ) . '</li>';
	echo '<li>' . esc_html__( 'Signed form token and WordPress nonce: a message must be sent from the guestbook page of this site, at least 2 seconds after the form was opened. A form left open too long expires and must be submitted again.', 'zzalgun-guestbook' ) . '</li>';
	echo '<li>' . esc_html__( 'Posting limits: one message per minute and five per hour from the same connection. The limits use temporary data, so they are best effort and may reset, for example when a cache is cleared.', 'zzalgun-guestbook' ) . '</li>';
	echo '<li>' . esc_html__( 'Duplicate check: a message that repeats one of the 20 most recent messages from the last 24 hours is refused, including messages that are private or waiting for review.', 'zzalgun-guestbook' ) . '</li>';
	echo '<li>' . esc_html__( 'Size limits: names up to 30 characters, messages up to 1,000 characters and a limited request size.', 'zzalgun-guestbook' ) . '</li>';
	echo '</ul>';
	echo '</div>';
}

/**
 * 추가 스팸 방지 카드 (GBOOK-35, v1.1.0 구성): 외부 서비스·개인정보 안내, 저장된 상태, Turnstile 사용, Site Key, Secret Key.
 *
 * Secret Key는 HTML에 다시 넣지 않습니다. 입력란은 비워 두고 저장 여부만 표시합니다.
 * "저장된 설정"은 설정 값만 뜻하며, 실제 검증이 성공한다는 뜻이 아닙니다.
 *
 * @return void
 */
function zzalgun_gbook_admin_render_turnstile_card() {
	$settings   = zzalgun_gbook_turnstile_settings();
	$has_secret = '' !== $settings['secret_key'];
	$option     = ZZALGUN_GBOOK_SETTINGS_OPTION;
	$hosts      = zzalgun_gbook_turnstile_expected_hosts();

	echo '<div class="zzalgun-gbook-admin-card">';
	echo '<div class="zzalgun-gbook-admin-card-head"><h2>' . esc_html__( 'Additional spam protection (Cloudflare Turnstile)', 'zzalgun-guestbook' ) . '</h2>';
	if ( $settings['enabled'] ) {
		echo '<span class="zzalgun-gbook-admin-status zzalgun-gbook-admin-status-on">' . esc_html__( 'Saved setting: on', 'zzalgun-guestbook' ) . '</span></div>';
		echo '<p class="zzalgun-gbook-admin-state">' . esc_html__( 'The Turnstile check is added to the guestbook form. This shows the saved setting only: post a test message on the guestbook page to confirm that verification works.', 'zzalgun-guestbook' ) . '</p>';
	} else {
		echo '<span class="zzalgun-gbook-admin-status">' . esc_html__( 'Saved setting: off', 'zzalgun-guestbook' ) . '</span></div>';
		echo '<p class="zzalgun-gbook-admin-state">' . esc_html__( 'Off by default. While it is off, the guestbook makes no requests to Cloudflare. The built-in spam protection works either way.', 'zzalgun-guestbook' ) . '</p>';
	}

	echo '<div class="zzalgun-gbook-admin-external">';
	echo '<p><strong>' . esc_html__( 'External service: Cloudflare Turnstile', 'zzalgun-guestbook' ) . '</strong></p>';
	// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Disclosure text naming the Turnstile host, not a loaded resource.
	echo '<p>' . esc_html__( 'When it is on, the guestbook form on your guestbook page loads a script from Cloudflare (challenges.cloudflare.com) to block automated spam. Visitors\' browsers connect to Cloudflare, which may receive their IP address, browser details and security check information.', 'zzalgun-guestbook' ) . '</p>';
	echo '<p>' . esc_html__( 'When a message is submitted, this site sends the visitor\'s Turnstile response token and your secret key to Cloudflare to verify the check. Nothing is sent while Turnstile is off.', 'zzalgun-guestbook' ) . '</p>';
	echo '<p>' . esc_html__( 'Before turning it on, update your privacy policy and make sure the use of this service meets the privacy rules that apply to your visitors. Turning it on does not meet those requirements by itself.', 'zzalgun-guestbook' ) . '</p>';
	echo '<p>';
	echo '<a href="' . esc_url( ZZALGUN_GBOOK_TURNSTILE_PRIVACY_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Cloudflare Privacy Policy', 'zzalgun-guestbook' ) . '</a> · ';
	echo '<a href="' . esc_url( ZZALGUN_GBOOK_TURNSTILE_TERMS_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Cloudflare Website Terms of Use', 'zzalgun-guestbook' ) . '</a> · ';
	echo '<a href="' . esc_url( ZZALGUN_GBOOK_TURNSTILE_GUIDE_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'How to get Turnstile keys', 'zzalgun-guestbook' ) . '</a>';
	echo '</p>';
	echo '</div>';

	echo '<table class="form-table" role="presentation"><tbody>';

	echo '<tr><th scope="row">' . esc_html__( 'Cloudflare Turnstile', 'zzalgun-guestbook' ) . '</th><td>';
	echo '<label for="zzalgun-gbook-turnstile-enabled"><input type="checkbox" id="zzalgun-gbook-turnstile-enabled" name="' . esc_attr( $option . '[turnstile_enabled]' ) . '" value="1"' . checked( $settings['enabled'], true, false ) . '> ' . esc_html__( 'Use Cloudflare Turnstile on the guestbook form', 'zzalgun-guestbook' ) . '</label>';
	echo '<p class="description"><strong>' . esc_html__( 'The guestbook works normally without turning this on.', 'zzalgun-guestbook' ) . '</strong></p>';
	echo '<p class="description">' . esc_html__( 'The key fields can be edited while this option is checked. Saving with it unchecked keeps the saved keys.', 'zzalgun-guestbook' ) . '</p>';
	echo '<p class="description">' . esc_html__( 'Create a widget in the Cloudflare dashboard with the Managed mode and add your site\'s domain to its hostnames.', 'zzalgun-guestbook' );
	if ( array() !== $hosts ) {
		/* translators: %s: hostname of this site. */
		echo ' ' . esc_html( sprintf( __( 'Expected hostname: %s', 'zzalgun-guestbook' ), implode( ', ', $hosts ) ) );
	}
	echo '</p></td></tr>';

	echo '<tr><th scope="row"><label for="zzalgun-gbook-turnstile-site-key">' . esc_html__( 'Site key', 'zzalgun-guestbook' ) . '</label></th><td>';
	echo '<input type="text" class="regular-text code" id="zzalgun-gbook-turnstile-site-key" name="' . esc_attr( $option . '[turnstile_site_key]' ) . '" value="' . esc_attr( $settings['site_key'] ) . '" maxlength="128" autocomplete="off" spellcheck="false">';
	echo '</td></tr>';

	echo '<tr><th scope="row"><label for="zzalgun-gbook-turnstile-secret-key">' . esc_html__( 'Secret key', 'zzalgun-guestbook' ) . '</label></th><td>';
	echo '<input type="password" class="regular-text code" id="zzalgun-gbook-turnstile-secret-key" name="' . esc_attr( $option . '[turnstile_secret_key]' ) . '" value="" maxlength="128" autocomplete="new-password" spellcheck="false" aria-describedby="zzalgun-gbook-turnstile-secret-status">';
	if ( $has_secret ) {
		echo '<p class="description" id="zzalgun-gbook-turnstile-secret-status">' . esc_html__( 'A secret key is saved. It is never shown again. Leave this field empty to keep it, or enter a new key to replace it.', 'zzalgun-guestbook' ) . '</p>';
		echo '<p><label for="zzalgun-gbook-turnstile-remove-secret"><input type="checkbox" id="zzalgun-gbook-turnstile-remove-secret" name="' . esc_attr( $option . '[turnstile_remove_secret]' ) . '" value="1"> ' . esc_html__( 'Remove the saved secret key', 'zzalgun-guestbook' ) . '</label></p>';
	} else {
		echo '<p class="description" id="zzalgun-gbook-turnstile-secret-status">' . esc_html__( 'No secret key is saved.', 'zzalgun-guestbook' ) . '</p>';
	}
	echo '</td></tr>';

	echo '</tbody></table>';
	echo '</div>';
}

/**
 * 관리자 공통 하단 정보 (방명록 관리·환경 설정·확인 화면 공통). 브랜드·제작자 고유 표기는 번역하지 않습니다.
 *
 * @return void
 */
function zzalgun_gbook_admin_render_footer() {
	echo '<footer class="zzalgun-gbook-admin-footer">';
	echo '<p><strong>ZZALGUN Guestbook</strong></p>';
	echo '<p>Designed &amp; Developed by ZZALGUN</p>';
	echo '<p>Copyright &copy; 2026 ZZALGUN</p>';
	echo '<p>Licensed under GPL v2 or later</p>';
	echo '<p><a href="' . esc_url( 'https://www.zzalgun.com/' ) . '" target="_blank" rel="noopener noreferrer">www.zzalgun.com</a></p>';
	echo '</footer>';
}

/**
 * 데이터 관리 카드 (GBOOK-36, v1.1.0 라디오): 플러그인 삭제 시 모든 데이터 삭제 / 방명록 글 보존.
 *
 * 신규 설치는 "모두 삭제"가 기본이며, 1.0.1 이하에서 업데이트한 사이트는 저장된 선택(없으면 보존)을 유지합니다.
 * 선택·저장만으로는 아무것도 지우지 않습니다. 실제 삭제는 WordPress의 플러그인 삭제 과정(uninstall.php)에서만 일어납니다.
 *
 * @return void
 */
function zzalgun_gbook_admin_render_data_card() {
	$delete   = zzalgun_gbook_get_display_flag( 'delete_data_on_uninstall' );
	$settings = get_option( ZZALGUN_GBOOK_SETTINGS_OPTION, array() );

	echo '<div class="zzalgun-gbook-admin-card">';
	echo '<h2 id="zzalgun-gbook-data-heading">' . esc_html__( 'Data management', 'zzalgun-guestbook' ) . '</h2>';

	if ( is_array( $settings ) && ! empty( $settings['uninstall_drop_failed'] ) ) {
		zzalgun_gbook_admin_notice( 'warning', __( 'The last time this plugin was deleted, the guestbook table could not be removed, so the entries are still in the database. To try again, delete the plugin from the Plugins screen. This notice is cleared when you save the settings.', 'zzalgun-guestbook' ) );
	} elseif ( is_array( $settings ) && ! empty( $settings['uninstall_incomplete'] ) ) {
		zzalgun_gbook_admin_notice( 'warning', __( 'The last time this plugin was deleted, its settings could not be removed completely. The Turnstile keys had already been cleared. To try again, delete the plugin from the Plugins screen. This notice is cleared when you save the settings.', 'zzalgun-guestbook' ) );
	}

	echo '<p>' . esc_html__( 'Choose what happens to the guestbook data when you delete the plugin from the Plugins screen.', 'zzalgun-guestbook' ) . '</p>';
	echo '<fieldset class="zzalgun-gbook-admin-choices" aria-labelledby="zzalgun-gbook-data-heading">';
	zzalgun_gbook_admin_render_choice( 'delete_data_on_uninstall', '1', $delete, __( 'Delete all guestbook data', 'zzalgun-guestbook' ), __( 'Deleting the plugin also removes the guestbook table with all entries, the plugin settings and the Recent Guestbook widget settings and placements. This is the default for new installations.', 'zzalgun-guestbook' ), 'zzalgun-gbook-admin-choice-danger' );
	zzalgun_gbook_admin_render_choice( 'delete_data_on_uninstall', '0', ! $delete, __( 'Keep guestbook entries', 'zzalgun-guestbook' ), __( 'Deleting the plugin keeps the entries in the database, so they appear again if you install and activate the plugin later. The plugin settings, including the Turnstile keys, are removed.', 'zzalgun-guestbook' ) );
	echo '</fieldset>';
	echo '<ul class="zzalgun-gbook-admin-notes">';
	echo '<li>' . esc_html__( 'Sites updated from version 1.0.1 or earlier keep their previous choice. If no choice was saved, entries are kept.', 'zzalgun-guestbook' ) . '</li>';
	echo '<li>' . esc_html__( 'In both cases the temporary spam protection data is removed when the plugin is deleted. Deactivating or updating the plugin keeps everything.', 'zzalgun-guestbook' ) . '</li>';
	echo '</ul>';
	echo '<div class="zzalgun-gbook-admin-warning">';
	echo '<p><strong>' . esc_html__( 'Deleted guestbook data cannot be recovered.', 'zzalgun-guestbook' ) . '</strong> ' . esc_html__( 'Back up your database before deleting the plugin. Choosing an option or saving the settings does not delete anything. Data is deleted only when the plugin itself is deleted from the Plugins screen.', 'zzalgun-guestbook' ) . '</p>';
	echo '</div>';
	echo '</div>';
}

/**
 * 사용 설명서의 복사용 숏코드 입력란 (읽기 전용, 누르면 전체 선택).
 *
 * @param string $code 숏코드 (코드의 고정 값).
 * @return string
 */
function zzalgun_gbook_admin_guide_code( $code ) {
	return '<p class="zzalgun-gbook-admin-code-wrap"><input type="text" class="zzalgun-gbook-admin-code code" readonly value="' . esc_attr( $code ) . '" size="' . esc_attr( (string) max( 20, strlen( $code ) + 2 ) ) . '" aria-label="' . esc_attr__( 'Shortcode to copy', 'zzalgun-guestbook' ) . '" spellcheck="false"></p>';
}

/**
 * 사용 설명서 항목 (실제 구현 기능 기준). 각 블록: array( 'p'|'list'|'code'|'note'|'html', 값 ).
 *
 * 'html' 블록은 이 함수 안에서 이스케이프를 마친 HTML만 넣습니다.
 *
 * @return array
 */
function zzalgun_gbook_admin_guide_sections() {
	$settings_url = zzalgun_gbook_admin_url( array( 'tab' => 'settings' ) );
	$policy_url   = admin_url( 'options-privacy.php?tab=policyguide' );

	$recent_rows = array(
		array( 'title', __( 'Any text. title="" hides the heading.', 'zzalgun-guestbook' ), __( 'Recent Guestbook', 'zzalgun-guestbook' ) ),
		array( 'count', '3, 5, 10', '5' ),
		array( 'author', 'yes, no', 'yes' ),
		array( 'date', 'yes, no', 'yes' ),
		array( 'excerpt', __( 'yes, no (first 60 characters of the message)', 'zzalgun-guestbook' ), 'yes' ),
		array( 'page_id', __( 'ID of a published page that contains [zzalgun_guestbook]', 'zzalgun-guestbook' ), __( 'None (no link)', 'zzalgun-guestbook' ) ),
	);

	$table  = '<table class="widefat striped zzalgun-gbook-admin-guide-table"><thead><tr>';
	$table .= '<th scope="col">' . esc_html__( 'Attribute', 'zzalgun-guestbook' ) . '</th>';
	$table .= '<th scope="col">' . esc_html__( 'Values', 'zzalgun-guestbook' ) . '</th>';
	$table .= '<th scope="col">' . esc_html__( 'Default', 'zzalgun-guestbook' ) . '</th>';
	$table .= '</tr></thead><tbody>';
	foreach ( $recent_rows as $row ) {
		$table .= '<tr><td><code>' . esc_html( $row[0] ) . '</code></td><td>' . esc_html( $row[1] ) . '</td><td>' . esc_html( $row[2] ) . '</td></tr>';
	}
	$table .= '</tbody></table>';

	return array(
		'start'     => array(
			__( 'Installation and getting started', 'zzalgun-guestbook' ),
			array(
				array(
					'list',
					array(
						__( 'Install the plugin from Plugins > Add New Plugin > Upload Plugin, or copy the zzalgun-guestbook folder into wp-content/plugins.', 'zzalgun-guestbook' ),
						__( 'Activate it on the Plugins screen. Activation creates the guestbook table in your database. Existing entries are never removed by activation.', 'zzalgun-guestbook' ),
						__( 'The guestbook is managed from ZZALGUN > Guestbook in the admin menu. Only administrators (users who can manage options) can open it.', 'zzalgun-guestbook' ),
					),
				),
				array( 'note', __( 'Network activation on WordPress Multisite is not supported. The plugin is designed for single WordPress sites.', 'zzalgun-guestbook' ) ),
			),
		),
		'page'      => array(
			__( 'Creating a guestbook on a page', 'zzalgun-guestbook' ),
			array(
				array(
					'list',
					array(
						__( 'Go to Pages > Add New Page and give the page a title, for example "Guestbook".', 'zzalgun-guestbook' ),
						__( 'Add the guestbook shortcode to the page content (see the next section) and publish the page.', 'zzalgun-guestbook' ),
						__( 'Open the page on your site. Visitors see the message form and the list of public entries.', 'zzalgun-guestbook' ),
					),
				),
				array( 'p', __( 'The guestbook works only in the content of a published page. It is not shown in posts, widgets, templates, password-protected pages or unpublished pages. Users who can edit content see a short notice there instead.', 'zzalgun-guestbook' ) ),
				array( 'p', __( 'All guestbook pages share the same entries. If you add the shortcode to more than one page, each page shows the same guestbook.', 'zzalgun-guestbook' ) ),
			),
		),
		'shortcode' => array(
			__( 'Adding the guestbook shortcode', 'zzalgun-guestbook' ),
			array(
				array( 'p', __( 'Copy this shortcode and paste it into the page content. In the block editor, add a Shortcode block and paste it there. The shortcode has no options.', 'zzalgun-guestbook' ) ),
				array( 'code', '[zzalgun_guestbook]' ),
				array( 'note', __( 'Page builders and some themes display page content in their own way. If the guestbook does not appear, check that the page content is rendered through the standard WordPress content output. Compatibility with page builders has not been tested.', 'zzalgun-guestbook' ) ),
			),
		),
		'publish'   => array(
			__( 'Publishing: right away or after review', 'zzalgun-guestbook' ),
			array(
				array( 'p', __( 'Choose how new messages are published in Settings > Publishing.', 'zzalgun-guestbook' ) ),
				array(
					'list',
					array(
						__( 'Publish right away (default): new messages are public as soon as they are posted.', 'zzalgun-guestbook' ),
						__( 'Publish after review: new messages are saved as private entries. Visitors see them only after you make them public in the Entries tab.', 'zzalgun-guestbook' ),
					),
				),
				array( 'p', __( 'A message waiting for review and a private entry are the same state. Use the Private filter in the Entries tab to find messages waiting for review, then use Make public. Messages waiting for review are not shown or counted on the guestbook page, in the page links or in the Recent Guestbook widget and shortcode.', 'zzalgun-guestbook' ) ),
				array( 'p', __( 'The form tells visitors which mode is in use. After posting, visitors see whether their message was posted or is waiting for review.', 'zzalgun-guestbook' ) ),
				array( 'note', __( 'Changing the setting applies only to messages posted afterwards. Existing entries keep their state. Spam protection works the same way in both modes.', 'zzalgun-guestbook' ) ),
			),
		),
		'single'    => array(
			__( 'Making an entry public or private, or deleting it', 'zzalgun-guestbook' ),
			array(
				array( 'p', __( 'Depending on the publishing setting, new messages are public right away or are saved as private entries that wait for review. In the Entries tab, each row has buttons for the actions that apply to it:', 'zzalgun-guestbook' ) ),
				array(
					'list',
					array(
						__( 'Make public: shows a private entry on the guestbook again.', 'zzalgun-guestbook' ),
						__( 'Make private: hides the entry from visitors. Administrators can still see it.', 'zzalgun-guestbook' ),
						__( 'Delete permanently: removes the entry from the database.', 'zzalgun-guestbook' ),
					),
				),
				array( 'p', __( 'Every action opens a confirmation screen first. Nothing changes until you confirm it.', 'zzalgun-guestbook' ) ),
				array( 'note', __( 'Permanently deleted entries cannot be restored. If you are not sure, make the entry private instead.', 'zzalgun-guestbook' ) ),
			),
		),
		'bulk'      => array(
			__( 'Selecting several entries and bulk actions', 'zzalgun-guestbook' ),
			array(
				array(
					'list',
					array(
						__( 'Select entries with the checkboxes. The checkbox in the table header selects or clears all entries on the current page.', 'zzalgun-guestbook' ),
						__( 'Choose Make public, Make private or Delete permanently under Bulk actions and click Apply.', 'zzalgun-guestbook' ),
						__( 'Check the list on the confirmation screen and confirm.', 'zzalgun-guestbook' ),
					),
				),
				array( 'p', __( 'Up to 100 entries can be processed at once. After the action, a notice shows how many entries were changed, skipped because they were already in that state, not found or failed.', 'zzalgun-guestbook' ) ),
			),
		),
		'list'      => array(
			__( 'Admin list: 30, 60 or 100 entries per page', 'zzalgun-guestbook' ),
			array(
				array(
					'list',
					array(
						__( 'Use All, Public and Private above the list to filter entries. The number of entries in the current filter is shown next to the page numbers.', 'zzalgun-guestbook' ),
						__( 'Choose 30, 60 or 100 entries per page at the top right of the list. The default is 30.', 'zzalgun-guestbook' ),
						__( 'Use the page numbers below the list to move between pages. Entries are listed from newest to oldest.', 'zzalgun-guestbook' ),
					),
				),
			),
		),
		'visitor'   => array(
			__( 'Visitor view: 5, 10 or 20 entries per page', 'zzalgun-guestbook' ),
			array(
				/* translators: %s: link to the Settings tab. */
				array( 'html', '<p>' . sprintf( esc_html__( 'Choose how many entries visitors see on each guestbook page in %s > Basic settings. The default is 10.', 'zzalgun-guestbook' ), '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'zzalgun-guestbook' ) . '</a>' ) . '</p>' ),
				array( 'p', __( 'Visitors see only public entries, newest first. Page links below the list go to the first page, the previous page, up to five nearby page numbers, the next page and the last page. This setting does not change the admin list.', 'zzalgun-guestbook' ) ),
				array( 'note', __( 'To keep the guestbook fast, visitors can browse about the newest 10,000 public entries. Older entries are kept and can be managed in the Entries tab.', 'zzalgun-guestbook' ) ),
			),
		),
		'title'     => array(
			__( 'Hiding the page title', 'zzalgun-guestbook' ),
			array(
				array( 'p', __( 'Turn on Hide page title in Settings > Display to hide the title of the guestbook page itself. Menus, the site title and other titles are not changed. The title is still available to screen readers.', 'zzalgun-guestbook' ) ),
				array(
					'list',
					array(
						__( 'Block themes: the Post Title block of the guestbook page is hidden.', 'zzalgun-guestbook' ),
						__( 'Classic themes: the usual title elements (entry-title, page-title) of the guestbook page are hidden.', 'zzalgun-guestbook' ),
					),
				),
				array( 'note', __( 'Themes and page builders that print the title in a different way may still show it. In that case, use the theme\'s own option to hide the title.', 'zzalgun-guestbook' ) ),
			),
		),
		'credit'    => array(
			__( 'Showing the plugin credit', 'zzalgun-guestbook' ),
			array(
				array( 'p', __( 'Turn on Show plugin credit in Settings > Display to show a small "ZZALGUN Guestbook" link below the public guestbook. It is off by default and is shown only if you turn it on. The Recent Guestbook widget and shortcode never show it.', 'zzalgun-guestbook' ) ),
			),
		),
		'date'      => array(
			__( 'Choosing the date format', 'zzalgun-guestbook' ),
			array(
				array( 'p', __( 'Choose how dates are shown in Settings > Display > Date format. The choice applies to the guestbook, the Recent Guestbook shortcode and widget, and the Entries list. Dates follow the site time zone in Settings > General. Stored dates and times do not change.', 'zzalgun-guestbook' ) ),
				array(
					'list',
					array(
						__( 'WordPress date format: follows Settings > General.', 'zzalgun-guestbook' ),
						__( 'YYYY.MM.DD, for example 2026.12.08. The default for new installations, recommended by ZZALGUN.', 'zzalgun-guestbook' ),
						__( 'YYYY-MM-DD, for example 2026-12-08.', 'zzalgun-guestbook' ),
						__( 'YYYY/MM/DD, for example 2026/12/08.', 'zzalgun-guestbook' ),
						__( 'Korean style YYYY년 MM월 DD일, for example 2026년 12월 08일.', 'zzalgun-guestbook' ),
						__( 'MM.DD, for example 12.08.', 'zzalgun-guestbook' ),
					),
				),
				array( 'p', __( 'Only the date part changes. Visitors still see the time in the WordPress time format. The Entries list always shows the year and the time: with the WordPress date format it keeps YYYY-MM-DD, and MM.DD is shown as YYYY.MM.DD.', 'zzalgun-guestbook' ) ),
				array( 'note', __( 'Sites updated from an earlier version keep the WordPress date format until you choose another one.', 'zzalgun-guestbook' ) ),
			),
		),
		'recent'    => array(
			__( 'Recent Guestbook widget and shortcode', 'zzalgun-guestbook' ),
			array(
				array( 'p', __( 'Shows the latest public entries, for example in a sidebar. It shows no form and no full list.', 'zzalgun-guestbook' ) ),
				array(
					'list',
					array(
						__( 'Classic widget areas: add the "ZZALGUN Recent Guestbook" widget in Appearance > Widgets and choose the title, number of entries, what to show and the guestbook page to link to.', 'zzalgun-guestbook' ),
						__( 'Block themes and page content: add a Shortcode block with the shortcode below.', 'zzalgun-guestbook' ),
					),
				),
				array( 'code', '[zzalgun_guestbook_recent]' ),
				array( 'html', $table ),
				array( 'p', __( 'For author, date and excerpt, the values no, 0, false and off hide the item. If all three are hidden, the excerpt is shown. The "Go to the guestbook" link appears only when page_id is a published page with the guestbook shortcode.', 'zzalgun-guestbook' ) ),
				array( 'p', __( 'Example:', 'zzalgun-guestbook' ) ),
				array( 'code', '[zzalgun_guestbook_recent title="Latest messages" count="3" date="no" page_id="123"]' ),
			),
		),
		'spam'      => array(
			__( 'Built-in spam protection', 'zzalgun-guestbook' ),
			array(
				array( 'p', __( 'These checks are always active and need no setup. They are listed in Settings > Built-in spam protection.', 'zzalgun-guestbook' ) ),
				array(
					'list',
					array(
						__( 'A hidden trap field that people cannot see.', 'zzalgun-guestbook' ),
						__( 'A signed form token and a WordPress nonce: messages must be sent from the guestbook page, at least 2 seconds after the form was opened. A form left open too long expires and must be submitted again.', 'zzalgun-guestbook' ),
						__( 'Posting limits: one message per minute and five per hour from the same connection. They use temporary data and are best effort.', 'zzalgun-guestbook' ),
						__( 'A duplicate check against the 20 most recent messages from the last 24 hours, including private entries.', 'zzalgun-guestbook' ),
						__( 'Limits on name length, message length and request size.', 'zzalgun-guestbook' ),
					),
				),
				array( 'note', __( 'No spam protection blocks all spam. If you receive spam, make the messages private or delete them, and consider turning on Cloudflare Turnstile or Publish after review.', 'zzalgun-guestbook' ) ),
			),
		),
		'turnstile' => array(
			__( 'Setting up Cloudflare Turnstile', 'zzalgun-guestbook' ),
			array(
				array( 'p', __( 'Turnstile is an optional extra spam check from Cloudflare. It is off by default, and you do not need it to run the guestbook. The built-in spam protection (hidden trap field, signed form token, posting limits and duplicate checks) is always on, with or without Turnstile.', 'zzalgun-guestbook' ) ),
				array(
					'list',
					array(
						__( 'In the Cloudflare dashboard, open Turnstile and add a widget in Managed mode. Add your site\'s domain to its hostnames.', 'zzalgun-guestbook' ),
						__( 'Copy the site key and the secret key.', 'zzalgun-guestbook' ),
						__( 'In Settings > Additional spam protection (Cloudflare Turnstile), check Use Cloudflare Turnstile, enter both keys and save. The key fields can be edited while the option is checked.', 'zzalgun-guestbook' ),
						__( 'Open the guestbook page and post a test message to check that it works.', 'zzalgun-guestbook' ),
					),
				),
				array( 'p', __( 'The saved secret key is never shown again. Leave the field empty to keep it, enter a new key to replace it, or use Remove the saved secret key. While Turnstile is on, both keys are required. Turning Turnstile off and saving keeps the saved keys.', 'zzalgun-guestbook' ) ),
				array( 'p', __( 'A message is posted only when Cloudflare confirms the check for your site\'s domain and the guestbook form. If the check fails or Cloudflare cannot be reached, the message is not posted. Cloudflare\'s test keys may not pass this domain check.', 'zzalgun-guestbook' ) ),
				array( 'p', __( 'The settings screen shows the saved setting (on or off). It does not test the connection: post a test message to confirm that verification works.', 'zzalgun-guestbook' ) ),
				array( 'note', __( 'When Turnstile is on, visitors\' browsers connect to Cloudflare. Update your privacy policy before turning it on.', 'zzalgun-guestbook' ) ),
			),
		),
		'privacy'   => array(
			__( 'Privacy', 'zzalgun-guestbook' ),
			array(
				array(
					'list',
					array(
						__( 'Stored with each entry: the name, the message, the date and time it was posted (UTC) and whether it is public. No email address, no account link and no IP address is stored with an entry. The guestbook sets no cookies.', 'zzalgun-guestbook' ),
						__( 'Spam protection stores a keyed hash of the visitor\'s IP address (for IPv6, of the /64 network) as temporary data with expiration times of 60 seconds and one hour. Expired records are no longer used, but they may remain in the database until WordPress removes them, or in an object cache until that cache does. This is pseudonymous data, not anonymous data.', 'zzalgun-guestbook' ),
						__( 'The form shows visitors a short notice that their name and message may be public and that they should not enter personal or sensitive information.', 'zzalgun-guestbook' ),
					),
				),
				/* translators: %s: link to the Privacy Policy Guide. */
				array( 'html', '<p>' . sprintf( esc_html__( 'Suggested text for your privacy policy is available in %s under ZZALGUN Guestbook. It is not added to your privacy policy automatically. Review it and adapt it to your site.', 'zzalgun-guestbook' ), '<a href="' . esc_url( $policy_url ) . '">' . esc_html__( 'Settings > Privacy > Policy Guide', 'zzalgun-guestbook' ) . '</a>' ) . '</p>' ),
				array( 'p', __( 'Requests to see or delete data: entries are not linked to an email address, so the plugin does not add an exporter or eraser to the WordPress privacy tools and does not match entries by name. Verify the identity of the person making the request first, then find the entries in the Entries tab and make them private or delete them.', 'zzalgun-guestbook' ) ),
				array( 'note', __( 'Which privacy rules apply and whether your site meets them depends on your site and its visitors. This plugin does not make your site compliant by itself.', 'zzalgun-guestbook' ) ),
			),
		),
		'uninstall' => array(
			__( 'Data retention and deleting the plugin', 'zzalgun-guestbook' ),
			array(
				array(
					'list',
					array(
						__( 'Deactivating the plugin keeps all entries and settings.', 'zzalgun-guestbook' ),
						__( 'Updating the plugin keeps all entries and settings.', 'zzalgun-guestbook' ),
						__( 'Choose what deleting the plugin does in Settings > Data management. New installations delete all guestbook data by default. Sites updated from version 1.0.1 or earlier keep their previous choice, and keep the entries if no choice was saved.', 'zzalgun-guestbook' ),
						__( 'Delete all guestbook data: deleting the plugin from the Plugins screen removes the guestbook table with all entries, the plugin settings including the Turnstile keys, the Recent Guestbook widget settings, the widget from widget areas and the temporary spam protection data. This cannot be undone.', 'zzalgun-guestbook' ),
						__( 'Keep guestbook entries: the guestbook table and its schema version stay in the database, so the entries appear again when you install and activate the plugin later. The plugin settings, including the Turnstile keys, and the temporary spam protection data are removed, and the settings return to their defaults.', 'zzalgun-guestbook' ),
					),
				),
				array( 'p', __( 'Only data that belongs to this plugin is removed. Posts, pages, comments, users, other widgets and other ZZALGUN plugins are not touched, and shortcodes in your pages stay as they are. Temporary data kept in an external object cache cannot be listed, so it is left for that cache to remove after it expires. Widget placements that WordPress saved for themes that are not active lose only this widget; everything else in them stays. If the guestbook table cannot be deleted, the entries stay, a notice appears in Settings after you install the plugin again, and you can delete the plugin again to retry.', 'zzalgun-guestbook' ) ),
				array( 'p', __( 'If the plugin settings cannot be deleted, for example because the database stops responding, the Turnstile keys are cleared first and only the data management choice is left. WordPress still removes the plugin files. Install the plugin again to see a notice in Settings, then delete it again to retry. Without reinstalling, a site administrator can remove the leftover setting with the WP-CLI command below. It does not print the setting\'s value.', 'zzalgun-guestbook' ) ),
				array( 'code', 'wp option delete zzalgun_gbook_settings' ),
				array( 'note', __( 'Back up your database before deleting the plugin. On Multisite, each site\'s own setting decides what is deleted for that site. Activating and deleting the plugin site by site has been verified in an isolated WordPress Multisite test environment. Network activation is not supported.', 'zzalgun-guestbook' ) ),
			),
		),
		'faq'       => array(
			__( 'Frequently asked questions', 'zzalgun-guestbook' ),
			array(
				array(
					'faq',
					array(
						array( __( 'The guestbook does not appear on my page.', 'zzalgun-guestbook' ), __( 'Check that it is a published page (not a post), that it is not password protected and that the content contains [zzalgun_guestbook]. Page builders may not display it.', 'zzalgun-guestbook' ) ),
						array( __( 'A deleted or private entry is still visible, or a new message does not appear.', 'zzalgun-guestbook' ), __( 'The guestbook page tells page cache plugins not to store it, and the plugin asks them to refresh the guestbook pages and pages with the Recent Guestbook shortcode after a message is posted, an entry is changed or the settings are saved. A copy cached before this version, or a cache that answers before WordPress runs (a CDN, a hosting cache or a static file served by the web server), can still show old content: delete that cache once, and exclude the actual guestbook page URL from such caches.', 'zzalgun-guestbook' ) ),
						array( __( 'I use WP Super Cache.', 'zzalgun-guestbook' ), __( 'No extra setting is needed in Simple or Expert mode: the guestbook page is not cached and is refreshed after changes. After updating this plugin, delete the cache once (Settings > WP Super Cache > Delete Cache). If you add the page to "Rejected URL Strings", use the path of the actual guestbook page as it appears in the address bar. Pages where the Recent Guestbook widget is shown in a sidebar are not refreshed automatically; exclude them from the cache if they must always be current.', 'zzalgun-guestbook' ) ),
						array( __( 'The Turnstile check succeeds but messages are refused.', 'zzalgun-guestbook' ), __( 'Most often the saved secret key is wrong or belongs to another widget. Copy the secret key again from the same Turnstile widget as the site key, enter it and save. Also check that the widget\'s hostnames include your site\'s domain.', 'zzalgun-guestbook' ) ),
						array( __( 'The page title is still shown.', 'zzalgun-guestbook' ), __( 'Your theme may print the title in a way the plugin cannot detect. Use the theme\'s own setting to hide it.', 'zzalgun-guestbook' ) ),
						array( __( 'A visitor\'s message was not posted.', 'zzalgun-guestbook' ), __( 'Messages are refused when they are sent too quickly, too often (more than one per minute or five per hour from the same connection), repeat a recent message or fail the Turnstile check. The visitor sees a short error message.', 'zzalgun-guestbook' ) ),
						array( __( 'A message was posted but does not appear.', 'zzalgun-guestbook' ), __( 'If Publish after review is on, new messages appear only after you make them public. Find them under the Private filter in the Entries tab.', 'zzalgun-guestbook' ) ),
						array( __( 'Can visitors edit or delete their messages?', 'zzalgun-guestbook' ), __( 'No. Only administrators can make entries private or delete them.', 'zzalgun-guestbook' ) ),
						array( __( 'Does the plugin send email notifications?', 'zzalgun-guestbook' ), __( 'No. Check the Entries tab for new messages.', 'zzalgun-guestbook' ) ),
						array( __( 'Does the plugin connect to external services?', 'zzalgun-guestbook' ), __( 'Only to Cloudflare, and only when you turn on Turnstile. With Turnstile off, the plugin makes no external requests.', 'zzalgun-guestbook' ) ),
					),
				),
			),
		),
	);
}

/**
 * 사용 설명서 탭 (GBOOK-36). 플러그인 내부 내용만 출력하며 외부 페이지를 불러오지 않습니다 (iframe·자동 요청 없음).
 *
 * @return void
 */
function zzalgun_gbook_admin_render_guide() {
	$product_url  = 'https://www.zzalgun.com/projects/guestbook/';
	$projects_url = 'https://www.zzalgun.com/projects/';

	echo '<div class="zzalgun-gbook-admin-card zzalgun-gbook-admin-guide-intro">';
	echo '<h2>' . esc_html__( 'User Guide', 'zzalgun-guestbook' ) . '</h2>';
	echo '<p>' . esc_html__( 'Open a topic to read it. Everything described here is part of this version of the plugin.', 'zzalgun-guestbook' ) . '</p>';
	echo '<p>' . esc_html__( 'A detailed manual is available on the official website.', 'zzalgun-guestbook' ) . ' ';
	echo '<a href="' . esc_url( $product_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open the official ZZALGUN Guestbook page', 'zzalgun-guestbook' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'zzalgun-guestbook' ) . '</span></a>';
	echo ' · <a href="' . esc_url( $projects_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'All ZZALGUN projects', 'zzalgun-guestbook' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'zzalgun-guestbook' ) . '</span></a></p>';
	echo '</div>';

	echo '<div class="zzalgun-gbook-admin-card zzalgun-gbook-admin-guide">';
	$number = 0;
	foreach ( zzalgun_gbook_admin_guide_sections() as $key => $section ) {
		++$number;
		echo '<details class="zzalgun-gbook-admin-guide-item" id="' . esc_attr( 'zzalgun-gbook-guide-' . $key ) . '"' . ( 1 === $number ? ' open' : '' ) . '>';
		echo '<summary>' . esc_html( number_format_i18n( $number ) . '. ' . $section[0] ) . '</summary>';
		echo '<div class="zzalgun-gbook-admin-guide-body">';
		foreach ( $section[1] as $block ) {
			zzalgun_gbook_admin_render_guide_block( $block[0], $block[1] );
		}
		echo '</div>';
		echo '</details>';
	}
	echo '</div>';
}

/**
 * 사용 설명서 블록 하나를 출력합니다.
 *
 * @param string       $type  p / list / code / note / faq / html.
 * @param string|array $value 내용.
 * @return void
 */
function zzalgun_gbook_admin_render_guide_block( $type, $value ) {
	switch ( $type ) {
		case 'list':
			echo '<ul>';
			foreach ( (array) $value as $item ) {
				echo '<li>' . esc_html( $item ) . '</li>';
			}
			echo '</ul>';
			break;
		case 'code':
			echo zzalgun_gbook_admin_guide_code( (string) $value ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 함수 안에서 이스케이프합니다.
			break;
		case 'note':
			echo '<p class="zzalgun-gbook-admin-guide-note">' . esc_html( (string) $value ) . '</p>';
			break;
		case 'faq':
			echo '<dl class="zzalgun-gbook-admin-guide-faq">';
			foreach ( (array) $value as $pair ) {
				echo '<dt>' . esc_html( $pair[0] ) . '</dt><dd>' . esc_html( $pair[1] ) . '</dd>';
			}
			echo '</dl>';
			break;
		case 'html':
			// zzalgun_gbook_admin_guide_sections()에서 이스케이프를 마친 고정 HTML입니다.
			echo wp_kses_post( (string) $value );
			break;
		default:
			echo '<p>' . esc_html( (string) $value ) . '</p>';
	}
}
