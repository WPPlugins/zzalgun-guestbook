<?php
/**
 * ZZALGUN Guestbook
 * Designed & Developed by ZZALGUN
 * Copyright (C) 2026 ZZALGUN
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Website: https://www.zzalgun.com/
 * Plugin: https://www.zzalgun.com/projects/guestbook/
 *
 * 전용 DB 테이블 스키마, 활성화, 스키마 버전 관리.
 *
 * 설계 기준: docs/architecture-v0.1.md B.1, B.1.5, B.11.7
 *
 * @package ZZALGUN_Guestbook
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 전용 테이블 이름을 돌려줍니다.
 *
 * 현재 사이트의 $wpdb->prefix와 고정 문자열로만 만들며, 사용자 입력을 쓰지 않습니다.
 *
 * @return string
 */
function zzalgun_gbook_table_name() {
	global $wpdb;

	return $wpdb->prefix . 'zzalgun_gbook_entries';
}

/**
 * 전용 테이블의 dbDelta()용 CREATE TABLE 구문을 돌려줍니다 (설계 문서 B.1.2).
 *
 * 형식 규칙(dbDelta): 컬럼 한 줄에 하나, PRIMARY KEY 뒤 공백 2칸,
 * KEY 이름 (컬럼,컬럼), IF NOT EXISTS / ENGINE / CHECK 사용 안 함.
 *
 * @return string
 */
function zzalgun_gbook_get_schema_sql() {
	global $wpdb;

	$table           = zzalgun_gbook_table_name();
	$charset_collate = $wpdb->get_charset_collate();

	return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(60) NOT NULL,
  content text NOT NULL,
  status tinyint(3) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY status_id (status,id)
) {$charset_collate};";
}

/**
 * 저장된 스키마 버전을 돌려줍니다. 없거나 형식이 잘못되었으면 빈 문자열입니다.
 *
 * @return string
 */
function zzalgun_gbook_get_installed_db_version() {
	$version = get_option( ZZALGUN_GBOOK_DB_VERSION_OPTION, '' );

	return is_scalar( $version ) ? (string) $version : '';
}

/**
 * 저장된 스키마 버전이 코드의 목표 버전보다 높은지 확인합니다 (다운그레이드 상황).
 *
 * @param string $installed 저장된 스키마 버전.
 * @return bool
 */
function zzalgun_gbook_is_newer_schema_installed( $installed ) {
	return '' !== $installed && version_compare( $installed, ZZALGUN_GBOOK_DB_VERSION, '>' );
}

/**
 * 목표 스키마 버전을 기록하고, 실제로 저장되었는지 확인합니다.
 *
 * @return bool
 */
function zzalgun_gbook_record_db_version() {
	update_option( ZZALGUN_GBOOK_DB_VERSION_OPTION, ZZALGUN_GBOOK_DB_VERSION, true );

	return ZZALGUN_GBOOK_DB_VERSION === zzalgun_gbook_get_installed_db_version();
}

/**
 * 전용 테이블이 존재하고 핵심 컬럼 5개와 인덱스 2개를 갖췄는지 확인합니다.
 *
 * - status 컬럼의 기본값이 0인지 확인합니다.
 * - status_id 인덱스가 정확히 (status, id) 순서인지 확인합니다.
 * - 메타데이터를 읽지 못하면 실패로 처리합니다.
 *
 * dbDelta()의 반환 메시지는 성공 판단에 쓰지 않습니다.
 *
 * @return bool
 */
function zzalgun_gbook_schema_is_valid() {
	global $wpdb;

	$table = zzalgun_gbook_table_name();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- 스키마 확인용 일회성 조회.
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

	if ( ! is_string( $found ) || 0 !== strcasecmp( $found, $table ) ) {
		return false;
	}

	// 테이블 이름은 zzalgun_gbook_table_name()의 고정 값이며 %i(식별자)로 넣습니다.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$describe = $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', $table ), ARRAY_A );

	$columns        = array();
	$status_default = null;
	foreach ( (array) $describe as $row ) {
		if ( ! isset( $row['Field'] ) ) {
			continue;
		}
		$columns[] = $row['Field'];
		if ( 'status' === $row['Field'] && isset( $row['Default'] ) ) {
			$status_default = $row['Default'];
		}
	}

	foreach ( array( 'id', 'name', 'content', 'status', 'created_at' ) as $column ) {
		if ( ! in_array( $column, $columns, true ) ) {
			return false;
		}
	}

	// 드라이버에 따라 정수 0 또는 문자열 '0'으로 반환됩니다. NULL, 빈 값, 0 이외의 값은 실패입니다.
	if ( ! is_scalar( $status_default ) || '0' !== (string) $status_default ) {
		return false;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$index_rows = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );

	$has_primary       = false;
	$status_id_columns = array();
	foreach ( (array) $index_rows as $row ) {
		if ( ! isset( $row['Key_name'], $row['Seq_in_index'], $row['Column_name'] ) ) {
			continue;
		}
		if ( 'PRIMARY' === $row['Key_name'] ) {
			$has_primary = true;
		}
		if ( 'status_id' === $row['Key_name'] ) {
			$status_id_columns[ (int) $row['Seq_in_index'] ] = $row['Column_name'];
		}
	}
	ksort( $status_id_columns );

	// status_id는 정확히 두 컬럼 (1: status, 2: id)이어야 합니다.
	return $has_primary && array(
		1 => 'status',
		2 => 'id',
	) === $status_id_columns;
}

/**
 * 전용 테이블을 dbDelta()로 만들거나 맞춘 뒤 결과를 검증합니다.
 *
 * - 테이블 삭제, 데이터 삭제·초기화는 하지 않습니다.
 * - DB 오류는 화면에 출력하지 않습니다 (서버 오류 로그 기록은 WordPress 기본 동작을 따름).
 * - SQL 오류가 있거나 검증에 실패하면 false를 돌려주며, 이때 버전 옵션은 기록하지 않습니다.
 *
 * @return bool 성공 여부.
 */
function zzalgun_gbook_install_schema() {
	global $wpdb;

	if ( ! function_exists( 'dbDelta' ) ) {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	}

	$show_errors = $wpdb->hide_errors();

	// 제3자 코드(필터 등)가 예외를 던져도 이전 오류 표시 상태를 복원합니다. 예외는 삼키지 않고 그대로 전파됩니다.
	try {
		dbDelta( zzalgun_gbook_get_schema_sql() );
		$db_error = $wpdb->last_error;

		$is_valid = ( '' === $db_error ) && zzalgun_gbook_schema_is_valid();
	} finally {
		$wpdb->show_errors( $show_errors );
	}

	return $is_valid;
}

/**
 * 이 플러그인이 멀티사이트 네트워크 전체에 활성화되어 있는지 확인합니다.
 *
 * @return bool
 */
function zzalgun_gbook_is_network_activated() {
	if ( ! is_multisite() ) {
		return false;
	}

	if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	return is_plugin_active_for_network( plugin_basename( ZZALGUN_GBOOK_FILE ) );
}

/**
 * 이 사이트에 Guestbook이 처음 설치되는지 확인합니다 (v1.1.0, ZZALGUN Plugin Standard 20장 3항).
 *
 * 설정 옵션, 스키마 버전 옵션, 전용 테이블이 모두 없을 때만 신규 설치로 봅니다.
 * 하나라도 남아 있으면 기존 설치(업그레이드, 보존 모드 삭제 후 재설치 등)이며, 기존 정책을 바꾸지 않습니다.
 * 테이블 조회에 실패하면 신규 설치로 보지 않습니다 (기존 데이터의 정책을 실수로 바꾸지 않기 위해).
 *
 * @return bool
 */
function zzalgun_gbook_is_fresh_install() {
	global $wpdb;

	if ( false !== get_option( 'zzalgun_gbook_settings', false ) || false !== get_option( ZZALGUN_GBOOK_DB_VERSION_OPTION, false ) ) {
		return false;
	}

	$table    = zzalgun_gbook_table_name();
	$suppress = $wpdb->suppress_errors( true );
	try {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- 활성화 때 1회 확인.
		$found    = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		$db_error = $wpdb->last_error;
	} finally {
		$wpdb->suppress_errors( $suppress );
	}

	return '' === $db_error && null === $found;
}

/**
 * 신규 설치의 기본 설정. 관리자 설정 정제 콜백을 그대로 통과하는 값만 넣습니다.
 *
 * - 게시 방식: 즉시 게시
 * - 플러그인 삭제 시 데이터: 모두 삭제 (신규 설치 기본값, 표준 20장 3항)
 * - 날짜 형식: YYYY.MM.DD ('ymd_dot', ZZALGUN Bulletin Board와 같은 신규 설치 기본값, DEC-FINAL-20).
 *   기존 설치(업그레이드·데이터 보존 후 재설치)는 이 값을 받지 않으며, 키가 없으면 'wp'로 이전 표시를 유지합니다.
 *
 * @return array
 */
function zzalgun_gbook_new_install_settings() {
	return array(
		'per_page'                 => 10,
		'publish_mode'             => 'immediate',
		'delete_data_on_uninstall' => true,
		'date_format'              => 'ymd_dot',
	);
}

/**
 * 활성화 훅 콜백.
 *
 * 1. 멀티사이트 네트워크 활성화이면 테이블을 만들기 전에 차단합니다 (B.11.7).
 *    오류 확인용 화면(network admin)에서 network_wide 인자 없이 다시 호출되는 경우도 막습니다.
 * 2. 저장된 스키마가 더 새 버전이면 테이블을 건드리지 않습니다 (자동 다운그레이드 금지).
 * 3. 테이블을 만들기 전에 신규 설치인지 확인합니다.
 * 4. dbDelta()로 테이블을 만들거나 맞추고 검증합니다. 실패하면 활성화를 중단하고 버전을 기록하지 않습니다.
 * 5. 성공한 경우에만 스키마 버전을 기록합니다.
 * 6. 신규 설치일 때만 기본 설정을 추가합니다 (add_option: 이미 있으면 아무것도 바꾸지 않음).
 *    기존 설치는 설정이 없어도 추가하지 않으며, 없는 삭제 설정은 "보존"으로 읽힙니다.
 *
 * @param bool $network_wide 네트워크 전체 활성화 여부.
 * @return void
 */
function zzalgun_gbook_activate( $network_wide = false ) {
	if ( is_multisite() && ( $network_wide || is_network_admin() ) ) {
		wp_die(
			esc_html__( 'ZZALGUN Guestbook does not support network activation. The plugin was not activated.', 'zzalgun-guestbook' ),
			esc_html__( 'Plugin activation blocked', 'zzalgun-guestbook' ),
			array( 'back_link' => true )
		);
	}

	if ( zzalgun_gbook_is_newer_schema_installed( zzalgun_gbook_get_installed_db_version() ) ) {
		return;
	}

	$fresh = zzalgun_gbook_is_fresh_install();

	if ( ! zzalgun_gbook_install_schema() ) {
		wp_die(
			esc_html__( 'ZZALGUN Guestbook could not create or verify its database table, so the plugin was not activated. No existing data was removed.', 'zzalgun-guestbook' ),
			esc_html__( 'Plugin activation failed', 'zzalgun-guestbook' ),
			array( 'back_link' => true )
		);
	}

	zzalgun_gbook_record_db_version();

	if ( $fresh ) {
		add_option( 'zzalgun_gbook_settings', zzalgun_gbook_new_install_settings(), '', false );
	}
}

/**
 * 관리자 요청에서 스키마 버전 차이를 확인하고, 필요할 때만 갱신합니다 (admin_init).
 *
 * WordPress는 플러그인 파일 교체(업데이트) 때 활성화 훅을 다시 실행하지 않으므로 이 확인이 필요합니다.
 *
 * - 버전이 같으면 아무것도 하지 않습니다 (자동 로드 옵션 비교만 하며 DB 조회 없음).
 * - manage_options 권한이 있는 관리자 요청에서만 갱신합니다. AJAX 요청에서는 하지 않습니다.
 * - 저장된 버전이 더 높으면 자동 다운그레이드하지 않습니다.
 * - 네트워크 활성화 상태이면 사이트별 테이블을 만들지 않습니다.
 * - 실패하면 버전을 올리지 않습니다. 재시도 제한이 없으므로 다음 관리자 요청에서 다시 시도합니다.
 *
 * @return void
 */
function zzalgun_gbook_maybe_upgrade_schema() {
	$installed = zzalgun_gbook_get_installed_db_version();

	if ( ZZALGUN_GBOOK_DB_VERSION === $installed ) {
		return;
	}

	if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( zzalgun_gbook_is_newer_schema_installed( $installed ) ) {
		return;
	}

	if ( zzalgun_gbook_is_network_activated() ) {
		return;
	}

	if ( zzalgun_gbook_install_schema() ) {
		zzalgun_gbook_record_db_version();
	}
}
