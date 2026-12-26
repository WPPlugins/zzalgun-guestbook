<?php
/**
 * ZZALGUN Guestbook
 * Designed & Developed by ZZALGUN
 * Copyright (C) 2026 ZZALGUN
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Website: https://www.zzalgun.com/
 * Plugin: https://www.zzalgun.com/projects/guestbook/
 *
 * 플러그인 삭제(Uninstall) 처리 (GBOOK-36). WordPress의 플러그인 삭제 과정에서만 실행됩니다.
 * 비활성화 때는 실행되지 않으며, 비활성화는 데이터와 설정을 모두 보존합니다.
 *
 * 사이트마다 (현재 사이트 기준, $wpdb->prefix):
 * 1. 항상 정리 — 작성 횟수 제한용 임시 데이터 (transient zzalgun_gbook_rl_i_{32자리 16진수}, zzalgun_gbook_rl_h_{32자리 16진수}와
 *    각 timeout), 1.0.0 진단 시험본의 임시 데이터 3개(정확한 이름).
 * 2. 데이터 보존 — 플러그인 설정 옵션 zzalgun_gbook_settings(Turnstile Site Key·Secret Key 포함)만 지우고 (먼저 비밀 키를 지운 값으로 바꾼 뒤 삭제),
 *    전용 테이블 {prefix}zzalgun_gbook_entries와 스키마 버전 옵션 zzalgun_gbook_db_version, 위젯 설정을 남깁니다.
 *    재설치·활성화 때 기존 테이블이 그대로 인식되고 (dbDelta + 검증), 스키마 버전이 남아 있어 다운그레이드 보호도 유지됩니다.
 * 3. 모든 데이터 삭제 (v1.1.0 신규 설치 기본값) — 전용 테이블을 DROP하고, 최근 방명록 위젯 설정 옵션(widget_zzalgun_gbook_recent)과
 *    위젯 영역 배치(sidebars_widgets, 다른 테마에 보관된 theme_mods_{테마}의 sidebars_widgets)에서 이 위젯의 정확한 ID(zzalgun_gbook_recent-{숫자})만 지웁니다.
 *    DROP이 확인된 경우에만 스키마 버전과 설정을 지웁니다. DROP에 실패하면 비밀 키를 포함한 설정을 지우고
 *    삭제 정책·실패 표시만 남기며 스키마 버전도 남깁니다 (재설치 후 다시 삭제할 수 있도록).
 * 설정 삭제 자체가 실패하면 비밀 키가 없는 값(삭제 정책과 uninstall_incomplete 표시)만 남습니다. WordPress는 uninstall 결과와 관계없이
 * 플러그인 파일을 지우므로, 다시 시도하려면 플러그인을 다시 설치한 뒤 삭제합니다. DB가 응답하지 않으면 정리를 보장할 수 없습니다.
 *
 * 설정 값이 없는 사이트(1.0.1 이하에서 설정을 저장하지 않은 사이트 등)는 보존으로 처리합니다.
 * 다른 WordPress 데이터(글·페이지·댓글·사용자, 다른 위젯과 그 순서 등)와 다른 ZZALGUN 플러그인의 데이터는 건드리지 않습니다.
 * 넓은 wildcard 삭제를 하지 않습니다. transient는 정확한 전용 접두어로 이름만 조회한 뒤, 이름 전체를 정규식으로 다시 검증한 것만 지웁니다.
 * 외부 객체 캐시에 있는 transient는 목록을 얻을 수 없으므로 그 캐시에 맡깁니다. 만료(60초, 첫 등록부터 1시간) 뒤에는 쓰이지 않지만,
 * 실제로 지워지는 시점은 캐시 구현에 따릅니다. DB의 만료된 transient도 WordPress가 다시 읽거나 정리할 때까지 남을 수 있습니다 (GBOOK-REVIEW-06).
 *
 * Multisite: 네트워크 활성화는 지원하지 않습니다(활성화 차단). 사이트별로 활성화했던 경우를 위해 각 사이트로 전환하여
 * 그 사이트 자신의 설정에 따라서만 처리합니다. 모든 사이트의 데이터를 무조건 지우지 않습니다. 사이트별 활성화·삭제 처리는 격리된 Multisite 시험 환경에서 검증했습니다(GBOOK-FINAL-01-R4).
 *
 * 이 파일은 플러그인 본체(zzalgun-guestbook.php)를 불러오지 않은 상태에서 실행되므로 이름을 직접 정의합니다.
 * 이름은 includes/db.php, includes/frontend.php, includes/security.php, includes/widget.php의 값과 같아야 합니다.
 *
 * @package ZZALGUN_Guestbook
 */

// WordPress의 플러그인 삭제 과정이 아니면 아무것도 하지 않습니다 (직접 접근 방지).
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// 삭제 대상이 정확히 이 플러그인인지 확인합니다 (WP_UNINSTALL_PLUGIN = 플러그인 기본 이름, 예: zzalgun-guestbook/zzalgun-guestbook.php).
if ( plugin_basename( __DIR__ . '/zzalgun-guestbook.php' ) !== WP_UNINSTALL_PLUGIN ) {
	exit;
}

/**
 * 플러그인 설정의 "삭제 시 데이터 삭제" 값. 없거나 잘못된 값은 false(보존)입니다.
 *
 * @param mixed $settings zzalgun_gbook_settings 옵션 값.
 * @return bool
 */
function zzalgun_gbook_uninstall_wants_delete( $settings ) {
	if ( ! is_array( $settings ) || ! isset( $settings['delete_data_on_uninstall'] ) ) {
		return false;
	}

	$value = $settings['delete_data_on_uninstall'];

	return true === $value || 1 === $value || '1' === $value;
}

/**
 * 현재 사이트 옵션 테이블에 남은 작성 횟수 제한 transient를 지웁니다.
 *
 * 정확한 접두어 4개로만 LIKE 조회하고(이스케이프), 결과 이름을 정규식으로 다시 확인한 것만 delete_option()합니다.
 *
 * @return void
 */
function zzalgun_gbook_uninstall_delete_transients() {
	global $wpdb;

	$prefixes = array(
		'_transient_zzalgun_gbook_rl_i_',
		'_transient_timeout_zzalgun_gbook_rl_i_',
		'_transient_zzalgun_gbook_rl_h_',
		'_transient_timeout_zzalgun_gbook_rl_h_',
	);

	$names = array();
	foreach ( $prefixes as $prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- 삭제 시 1회 정리. 접두어는 고정 값입니다.
		$found = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		if ( is_array( $found ) ) {
			$names = array_merge( $names, $found );
		}
	}

	foreach ( array_unique( $names ) as $name ) {
		if ( is_string( $name ) && 1 === preg_match( '/\A_transient_(?:timeout_)?zzalgun_gbook_rl_[ih]_[0-9a-f]{32}\z/', $name ) ) {
			delete_option( $name );
		}
	}
}

/**
 * 현재 사이트의 전용 테이블을 삭제합니다. 이름은 현재 사이트 접두어 + 고정 이름이며 형식을 다시 확인합니다.
 *
 * @return bool 테이블이 없어졌는지.
 */
function zzalgun_gbook_uninstall_drop_table() {
	global $wpdb;

	$table = $wpdb->prefix . 'zzalgun_gbook_entries';
	if ( 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/', $table ) ) {
		return false;
	}

	$suppress = $wpdb->suppress_errors( true );
	try {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- 사용자가 선택한 삭제 모드에서만 실행합니다.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		$db_error = $wpdb->last_error;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	} finally {
		$wpdb->suppress_errors( $suppress );
	}

	return '' === $db_error && null === $exists;
}

/**
 * 위젯 영역 배치(sidebars_widgets)에서 최근 방명록 위젯 인스턴스 ID만 뺍니다 (v1.1.0).
 *
 * 정확한 형식(zzalgun_gbook_recent-{숫자})의 ID만 대상으로 하며, 다른 위젯과 그 순서, 위젯 영역 이름은 그대로 둡니다.
 * 바뀐 것이 있을 때만 저장합니다. 다른 테마에 보관된 배치는 zzalgun_gbook_uninstall_remove_theme_mods_widget_refs()가 같은 규칙으로 다룹니다.
 *
 * @return void
 */
function zzalgun_gbook_uninstall_remove_widget_refs() {
	$sidebars = get_option( 'sidebars_widgets', null );
	if ( ! is_array( $sidebars ) ) {
		return;
	}

	$changed = false;
	foreach ( $sidebars as $area => $widgets ) {
		if ( 'array_version' === $area || ! is_array( $widgets ) ) {
			continue;
		}
		$kept = array();
		foreach ( $widgets as $widget_id ) {
			if ( is_string( $widget_id ) && 1 === preg_match( '/\Azzalgun_gbook_recent-[0-9]+\z/', $widget_id ) ) {
				$changed = true;
				continue;
			}
			$kept[] = $widget_id;
		}
		$sidebars[ $area ] = $kept;
	}

	if ( $changed ) {
		update_option( 'sidebars_widgets', $sidebars );
	}
}

/**
 * 다른 테마에 보관된 위젯 배치에서 최근 방명록 위젯 인스턴스 ID만 뺍니다 (v1.1.0).
 *
 * WordPress는 테마를 바꿀 때 이전 테마의 배치를 그 테마의 theme_mods_{stylesheet} 옵션에
 * 'sidebars_widgets' => array( 'time' => ..., 'data' => array( 영역 => array( 위젯 ID ... ) ) ) 형태로 보관합니다 (switch_theme()).
 * 이 구조와 정확한 ID 형식(zzalgun_gbook_recent-{숫자})이 모두 맞을 때만 그 ID를 빼고, 다른 위젯·순서·테마 설정은 그대로 둡니다.
 * 이 위젯 ID가 있었던 옵션만 저장합니다. 구조가 다르면 아무것도 바꾸지 않습니다.
 *
 * @return void
 */
function zzalgun_gbook_uninstall_remove_theme_mods_widget_refs() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- 삭제 시 1회 이름 조회. 접두어는 고정 값입니다.
	$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'theme_mods_' ) . '%' ) );

	foreach ( (array) $names as $name ) {
		if ( ! is_string( $name ) || 0 !== strpos( $name, 'theme_mods_' ) ) {
			continue;
		}
		$mods = get_option( $name, null );
		if ( ! is_array( $mods ) || ! isset( $mods['sidebars_widgets'] ) || ! is_array( $mods['sidebars_widgets'] ) || ! isset( $mods['sidebars_widgets']['data'] ) || ! is_array( $mods['sidebars_widgets']['data'] ) ) {
			continue;
		}

		$changed = false;
		foreach ( $mods['sidebars_widgets']['data'] as $area => $widgets ) {
			if ( ! is_array( $widgets ) ) {
				continue;
			}
			$kept = array();
			foreach ( $widgets as $widget_id ) {
				if ( is_string( $widget_id ) && 1 === preg_match( '/\Azzalgun_gbook_recent-[0-9]+\z/', $widget_id ) ) {
					$changed = true;
					continue;
				}
				$kept[] = $widget_id;
			}
			$mods['sidebars_widgets']['data'][ $area ] = $kept;
		}

		if ( $changed ) {
			update_option( $name, $mods );
		}
	}
}

/**
 * 설정 옵션을 지웁니다. 지우기 전에 먼저 비밀 키가 없는 값으로 바꿔 둡니다 (v1.1.0).
 *
 * WordPress의 delete_option()은 DB 삭제가 실패해도 같은 요청 안에서는 옵션이 없는 것으로 기록하므로,
 * 실패한 뒤에 값을 바꾸려 하면 다시 실패합니다. 그래서 순서를 "비밀 키 제거 → 삭제"로 둡니다.
 * 삭제가 실패하면 성공으로 처리하지 않고, 비밀 키가 없는 값(삭제 정책과 실패 표시)만 남깁니다.
 * DB 자체가 응답하지 않으면 비밀 키도 남을 수 있습니다 (강제 정리는 하지 않습니다).
 *
 * @param bool $delete_policy 남길 삭제 정책 값.
 * @return bool 설정이 지워졌는지.
 */
function zzalgun_gbook_uninstall_remove_settings( $delete_policy ) {
	// 저장된 설정이 없으면 할 일이 없습니다 (새 행을 만들지 않음).
	if ( false === get_option( 'zzalgun_gbook_settings', false ) ) {
		return true;
	}

	update_option(
		'zzalgun_gbook_settings',
		array(
			'delete_data_on_uninstall' => (bool) $delete_policy,
			'uninstall_incomplete'     => true,
		),
		false
	);

	return delete_option( 'zzalgun_gbook_settings' );
}

/**
 * 현재 사이트를 정리합니다.
 *
 * @return void
 */
function zzalgun_gbook_uninstall_site() {
	$settings = get_option( 'zzalgun_gbook_settings', array() );
	$delete   = zzalgun_gbook_uninstall_wants_delete( $settings );

	// 1. 항상: 임시 보안 데이터.
	zzalgun_gbook_uninstall_delete_transients();
	// 1.0.0 진단용 시험본(GBOOK-39)이 남겼을 수 있는 임시 데이터 (만료 시간이 있는 transient, 정확한 이름만).
	delete_transient( 'zzalgun_gbook_ts_diag' );
	delete_transient( 'zzalgun_gbook_ts_test' );
	delete_transient( 'zzalgun_gbook_ts_compare' );

	// 2. 보존 모드: 설정(Turnstile Secret Key 포함)만 지우고, 테이블과 스키마 버전을 남깁니다.
	if ( ! $delete ) {
		zzalgun_gbook_uninstall_remove_settings( false );
		return;
	}

	// 3. 삭제 모드: 테이블을 먼저 지우고, 위젯 설정과 위젯 영역(현재 테마와 다른 테마에 보관된 배치)의 이 위젯 배치를 지웁니다.
	$dropped = zzalgun_gbook_uninstall_drop_table();
	zzalgun_gbook_uninstall_remove_widget_refs();
	zzalgun_gbook_uninstall_remove_theme_mods_widget_refs();
	delete_option( 'widget_zzalgun_gbook_recent' );

	if ( $dropped ) {
		delete_option( 'zzalgun_gbook_db_version' );
		zzalgun_gbook_uninstall_remove_settings( true );
		return;
	}

	// 테이블 삭제 실패: 성공으로 처리하지 않습니다. 비밀 키 등 다른 설정은 지우고, 다시 삭제할 수 있도록 삭제 정책과
	// 실패 표시만 남깁니다. 스키마 버전도 남겨 재설치 때 남은 테이블과 정책이 그대로 인식되게 합니다.
	update_option(
		'zzalgun_gbook_settings',
		array(
			'delete_data_on_uninstall' => true,
			'uninstall_drop_failed'    => true,
		),
		false
	);
}

if ( is_multisite() ) {
	$zzalgun_gbook_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( (array) $zzalgun_gbook_site_ids as $zzalgun_gbook_site_id ) {
		switch_to_blog( (int) $zzalgun_gbook_site_id );
		try {
			zzalgun_gbook_uninstall_site();
		} finally {
			restore_current_blog();
		}
	}
} else {
	zzalgun_gbook_uninstall_site();
}
