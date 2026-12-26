<?php
/**
 * ZZALGUN Guestbook
 * Designed & Developed by ZZALGUN
 * Copyright (C) 2026 ZZALGUN
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Website: https://www.zzalgun.com/
 * Plugin: https://www.zzalgun.com/projects/guestbook/
 *
 * 방문자 화면: [zzalgun_guestbook] 숏코드(공개 Page 본문 전용), 작성 폼, 공개 글 목록, 페이지네이션.
 *
 * 설계 기준: docs/architecture-v0.1.md B.2, B.3, C.1.5, C.2, D.2, B.14.16
 *
 * 등록 POST 처리와 스팸 방어는 submission.php·security.php에 있습니다.
 *
 * @package ZZALGUN_Guestbook
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 페이지 번호 GET 파라미터 이름 (B.2).
 */
define( 'ZZALGUN_GBOOK_PAGE_PARAM', 'zzalgun_gbook_page' );

/**
 * 관리자 설정 옵션 이름 (D.2 추천안). STEP 5-B에서는 읽기만 합니다.
 */
define( 'ZZALGUN_GBOOK_SETTINGS_OPTION', 'zzalgun_gbook_settings' );

/**
 * 공개 목록 조회에 허용하는 최대 OFFSET (E-6 초기 보호 기준, STEP 5-B-R 승인).
 *
 * (페이지 - 1) × 표시 개수가 이 값을 넘는 페이지는 목록을 조회하지 않습니다.
 */
define( 'ZZALGUN_GBOOK_MAX_OFFSET', 10000 );

/**
 * 날짜 형식 선택지 (v1.1.0). 키 => PHP 날짜 형식이며 '' 는 WordPress 설정 > 일반의 날짜 형식입니다.
 * 키·순서·형식은 ZZALGUN Bulletin Board(BBOARD-UI-02-R1)의 선택지와 같습니다. 허용 목록 밖의 값은 쓰지 않습니다.
 */
define(
	'ZZALGUN_GBOOK_DATE_FORMATS',
	array(
		'wp'        => '',
		'ymd_dot'   => 'Y.m.d',
		'ymd_dash'  => 'Y-m-d',
		'ymd_slash' => 'Y/m/d',
		'ymd_ko'    => 'Y년 m월 d일',
		'md_dot'    => 'm.d',
	)
);

/**
 * 플러그인 자산 URL (고정 상대 경로만 사용).
 *
 * @param string $relative 플러그인 폴더 기준 상대 경로 (코드의 고정 값).
 * @return string
 */
function zzalgun_gbook_asset_url( $relative ) {
	return plugins_url( $relative, ZZALGUN_GBOOK_FILE );
}

/**
 * 자산 버전 문자열. 파일 수정 시각을 붙여 파일이 바뀌면 브라우저 캐시를 갱신합니다.
 *
 * @param string $relative 플러그인 폴더 기준 상대 경로 (코드의 고정 값).
 * @return string
 */
function zzalgun_gbook_asset_version( $relative ) {
	$path = ZZALGUN_GBOOK_DIR . $relative;
	$time = is_readable( $path ) ? filemtime( $path ) : false;

	return false !== $time ? ZZALGUN_GBOOK_VERSION . '.' . $time : ZZALGUN_GBOOK_VERSION;
}

/**
 * 화면 표시 설정(GBOOK-34)을 읽습니다. 없거나 잘못된 값은 false(꺼짐)입니다.
 *
 * @param string $key hide_page_title / show_credit.
 * @return bool
 */
function zzalgun_gbook_get_display_flag( $key ) {
	$settings = get_option( ZZALGUN_GBOOK_SETTINGS_OPTION, array() );

	if ( ! is_array( $settings ) || ! isset( $settings[ $key ] ) ) {
		return false;
	}

	return true === $settings[ $key ] || 1 === $settings[ $key ] || '1' === $settings[ $key ];
}

/**
 * 날짜 형식 설정 키 (v1.1.0). 저장 값이 없거나 허용 목록 밖이면 'wp'(WordPress 날짜 형식, 이전과 같은 표시)입니다.
 *
 * @return string ZZALGUN_GBOOK_DATE_FORMATS의 키.
 */
function zzalgun_gbook_get_date_format_key() {
	$settings = get_option( ZZALGUN_GBOOK_SETTINGS_OPTION, array() );
	$key      = ( is_array( $settings ) && isset( $settings['date_format'] ) && is_string( $settings['date_format'] ) ) ? $settings['date_format'] : 'wp';

	return array_key_exists( $key, ZZALGUN_GBOOK_DATE_FORMATS ) ? $key : 'wp';
}

/**
 * 페이지당 표시 개수를 돌려줍니다.
 *
 * 설정 배열의 per_page 키를 읽습니다 (STEP 5-B 임시 연동 규약, 최종 확정 아님).
 * 허용값은 5 / 10 / 20뿐이며, 설정이 없거나 다른 값이면 10입니다. 옵션을 저장하지 않습니다.
 *
 * @return int
 */
function zzalgun_gbook_get_per_page() {
	$settings = get_option( ZZALGUN_GBOOK_SETTINGS_OPTION, array() );

	if ( ! is_array( $settings ) || ! isset( $settings['per_page'] ) ) {
		return 10;
	}

	$value = $settings['per_page'];

	if ( is_int( $value ) && in_array( $value, array( 5, 10, 20 ), true ) ) {
		return $value;
	}

	// 문자열은 정확히 '5', '10', '20'일 때만 인정합니다 ('10abc', ' 10', '10.0' 등은 거부).
	if ( is_string( $value ) && in_array( $value, array( '5', '10', '20' ), true ) ) {
		return (int) $value;
	}

	return 10;
}

/**
 * 현재 페이지 번호를 돌려줍니다 (C.2).
 *
 * - 문자열이 아니면(배열 등) 1페이지
 * - 1 이상의 10진수 정수만 허용합니다. 부호, 공백, 앞자리 0, 소수, 지수 표기는 거부합니다.
 * - PHP 정수 범위를 넘는 값은 잘못된 입력으로 보고 1페이지로 처리합니다 (정수 유효성 검증).
 * - 정수로 유효하지만 OFFSET 상한을 넘는 페이지는 그대로 돌려주며,
 *   zzalgun_gbook_get_public_entries()가 곱셈 전에 상한을 검사해 범위 초과로 처리합니다 (E-6).
 *
 * @param int $per_page 페이지당 표시 개수 (호환용 인자).
 * @return int
 */
function zzalgun_gbook_get_current_page( $per_page ) {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 읽기 전용 화면 이동 값이며 아래에서 정수로 검증합니다.
	if ( ! isset( $_GET[ ZZALGUN_GBOOK_PAGE_PARAM ] ) || ! is_string( $_GET[ ZZALGUN_GBOOK_PAGE_PARAM ] ) ) {
		return 1;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- 아래 정규식과 filter_var로 검증합니다.
	$raw = wp_unslash( $_GET[ ZZALGUN_GBOOK_PAGE_PARAM ] );

	if ( ! preg_match( '/^[1-9][0-9]*$/', $raw ) ) {
		return 1;
	}

	$page = filter_var(
		$raw,
		FILTER_VALIDATE_INT,
		array(
			'options' => array(
				'min_range' => 1,
				'max_range' => PHP_INT_MAX,
			),
		)
	);

	return false === $page ? 1 : $page;
}

/**
 * 공개 글 한 페이지를 조회합니다 (B.2).
 *
 * 공개 글(status = 1)을 id 최신순으로 per_page + 1건 읽어 다음 페이지 여부를 판단합니다. COUNT는 쓰지 않습니다.
 * 같은 요청 안에서 같은 페이지·표시 개수를 다시 요청하면 이전 결과를 재사용합니다 (숏코드 중복 배치 대비).
 *
 * @param int $page     페이지 번호 (1 이상).
 * @param int $per_page 페이지당 표시 개수.
 * OFFSET이 ZZALGUN_GBOOK_MAX_OFFSET을 넘는 페이지는 곱셈 전에 판정해 조회하지 않습니다.
 *
 * @return array {
 *     @type bool  $ok           조회 성공 여부. false이면 DB 오류이며 entries는 비어 있습니다.
 *     @type array $entries      표시할 글 (name, content, created_at). 최대 per_page건.
 *     @type bool  $has_more     다음 페이지가 있는지.
 *     @type bool  $out_of_range OFFSET 상한을 넘어 조회하지 않았는지.
 * }
 */
function zzalgun_gbook_get_public_entries( $page, $per_page ) {
	global $wpdb;

	static $cache = array();

	$page     = max( 1, (int) $page );
	$per_page = max( 1, (int) $per_page );
	$key      = $page . ':' . $per_page;

	if ( isset( $cache[ $key ] ) ) {
		return $cache[ $key ];
	}

	// 곱셈 전에 상한 검사: (page - 1) × per_page ≤ MAX_OFFSET ⇔ page ≤ intdiv( MAX_OFFSET, per_page ) + 1.
	if ( $page > intdiv( ZZALGUN_GBOOK_MAX_OFFSET, $per_page ) + 1 ) {
		$cache[ $key ] = array(
			'ok'           => true,
			'entries'      => array(),
			'has_more'     => false,
			'out_of_range' => true,
		);
		return $cache[ $key ];
	}

	$table  = zzalgun_gbook_table_name();
	$offset = ( $page - 1 ) * $per_page;

	$show_errors = $wpdb->hide_errors();

	// 제3자 코드(필터 등)가 예외를 던져도 이전 오류 표시 상태를 복원합니다. 예외는 삼키지 않고 그대로 전파됩니다.
	try {
		// 테이블 이름은 zzalgun_gbook_table_name()의 고정 값(%i 식별자)이며, 값은 모두 %d로 넣습니다.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, content, created_at FROM %i WHERE status = 1 ORDER BY id DESC LIMIT %d OFFSET %d', $table, $per_page + 1, $offset ), ARRAY_A );

		$db_error = $wpdb->last_error;
	} finally {
		$wpdb->show_errors( $show_errors );
	}

	if ( '' !== $db_error || ! is_array( $rows ) ) {
		$result = array(
			'ok'           => false,
			'entries'      => array(),
			'has_more'     => false,
			'out_of_range' => false,
		);
	} else {
		$result = array(
			'ok'           => true,
			'entries'      => array_slice( $rows, 0, $per_page ),
			'has_more'     => count( $rows ) > $per_page,
			'out_of_range' => false,
		);
	}

	$cache[ $key ] = $result;

	return $result;
}

/**
 * 공개 글 수를 상한까지만 셉니다 (v1.1.0 숫자형 페이지네이션).
 *
 * 공개 글(status = 1)만 status_id(status,id) 인덱스 범위에서 최대 $limit건까지 세며, 표 전체를 세지 않습니다.
 * 비공개·승인 대기 글은 세지 않습니다. 같은 요청 안에서는 결과를 재사용하며, 영구 캐시·카운터 테이블은 쓰지 않습니다.
 *
 * @param int $limit 셀 최대 행 수 (1 이상).
 * @return int|null 공개 글 수(최대 $limit). DB 오류이면 null.
 */
function zzalgun_gbook_count_public_entries( $limit ) {
	global $wpdb;

	static $cache = array();

	$limit = max( 1, (int) $limit );
	if ( array_key_exists( $limit, $cache ) ) {
		return $cache[ $limit ];
	}

	$show_errors = $wpdb->hide_errors();
	try {
		// 테이블 이름은 고정 값(%i), 상한은 %d입니다.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count    = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM (SELECT 1 FROM %i WHERE status = 1 LIMIT %d) AS zzalgun_gbook_c', zzalgun_gbook_table_name(), $limit ) );
		$db_error = $wpdb->last_error;
	} finally {
		$wpdb->show_errors( $show_errors );
	}

	$cache[ $limit ] = ( '' === $db_error && null !== $count && is_numeric( $count ) ) ? (int) $count : null;

	return $cache[ $limit ];
}

/**
 * 공개 목록 페이지 이동 HTML (v1.1.0).
 *
 * - 처음 · 이전 · 현재 페이지를 가운데에 둔 최대 5개 번호 · 다음 · 마지막. 현재 페이지는 aria-current="page".
 * - 첫 페이지에서는 처음·이전을, 마지막 페이지에서는 다음·마지막을 출력하지 않습니다. 한 페이지뿐이면 출력하지 않습니다.
 * - 페이지 수는 공개 글만, 조회 가능한 마지막 페이지(OFFSET 상한)까지만 계산하며 그 너머로는 연결하지 않습니다.
 * - 글 수를 셀 수 없으면 페이지 수를 추정하지 않고 이전·다음 링크만 출력합니다.
 * - 일반 HTML 링크이며 JavaScript·아이콘 라이브러리를 쓰지 않습니다.
 *
 * @param int  $page     현재 페이지.
 * @param int  $per_page 페이지당 표시 개수.
 * @param bool $has_more 현재 페이지 다음에 공개 글이 있는지.
 * @return string
 */
function zzalgun_gbook_render_pagination( $page, $per_page, $has_more ) {
	$max_page = intdiv( ZZALGUN_GBOOK_MAX_OFFSET, $per_page ) + 1;

	if ( $page <= 1 && ! $has_more ) {
		return '';
	}

	$nav_open = '<nav class="zzalgun-gbook-pagination" aria-label="' . esc_attr__( 'Guestbook pages', 'zzalgun-guestbook' ) . '">';
	$max_rows = $max_page * $per_page;
	$count    = zzalgun_gbook_count_public_entries( $max_rows + 1 );

	// 글 수를 셀 수 없음: 이전·다음 링크만 (조회 가능한 마지막 페이지 너머로는 연결하지 않음).
	if ( null === $count ) {
		$prev = $page > 1 ? zzalgun_gbook_page_url( $page - 1 ) : '';
		$next = ( $has_more && $page < $max_page ) ? zzalgun_gbook_page_url( $page + 1 ) : '';
		if ( '' === $prev && '' === $next ) {
			return '';
		}
		$html = $nav_open;
		if ( '' !== $prev ) {
			$html .= '<a class="zzalgun-gbook-prev" rel="prev" href="' . esc_url( $prev ) . '">' . esc_html__( 'Newer messages', 'zzalgun-guestbook' ) . '</a>';
		}
		if ( '' !== $next ) {
			$html .= '<a class="zzalgun-gbook-next" rel="next" href="' . esc_url( $next ) . '">' . esc_html__( 'Older messages', 'zzalgun-guestbook' ) . '</a>';
		}
		return $html . '</nav>';
	}

	$capped = $count > $max_rows;
	$total  = max( 1, (int) ceil( min( $count, $max_rows ) / $per_page ) );
	// 동시에 글이 지워진 경우에도 현재 페이지는 범위 안에 둡니다 (현재 페이지는 이미 조회 가능 범위로 확인됨).
	$total = min( $max_page, max( $total, $page ) );

	if ( $total <= 1 ) {
		return '';
	}

	$start = max( 1, $page - 2 );
	$end   = min( $total, $start + 4 );
	$start = max( 1, $end - 4 );

	$items = array();
	if ( $page > 1 ) {
		$items[] = zzalgun_gbook_pagination_link( zzalgun_gbook_page_url( 1 ), 'first', '&laquo;', __( 'First', 'zzalgun-guestbook' ), __( 'First page', 'zzalgun-guestbook' ) );
		$items[] = zzalgun_gbook_pagination_link( zzalgun_gbook_page_url( $page - 1 ), 'prev', '&lsaquo;', __( 'Previous', 'zzalgun-guestbook' ), __( 'Previous page', 'zzalgun-guestbook' ) );
	}
	for ( $i = $start; $i <= $end; $i++ ) {
		/* translators: %s: page number. */
		$label = sprintf( __( 'Page %s', 'zzalgun-guestbook' ), number_format_i18n( $i ) );
		if ( $i === $page ) {
			$items[] = '<li><span class="zzalgun-gbook-page-number zzalgun-gbook-current" aria-current="page"><span class="zzalgun-gbook-sr">' . esc_html( $label ) . '</span><span aria-hidden="true">' . esc_html( number_format_i18n( $i ) ) . '</span></span></li>';
		} else {
			$items[] = '<li><a class="zzalgun-gbook-page-number" href="' . esc_url( zzalgun_gbook_page_url( $i ) ) . '"><span class="zzalgun-gbook-sr">' . esc_html( $label ) . '</span><span aria-hidden="true">' . esc_html( number_format_i18n( $i ) ) . '</span></a></li>';
		}
	}
	if ( $page < $total ) {
		$items[] = zzalgun_gbook_pagination_link( zzalgun_gbook_page_url( $page + 1 ), 'next', '&rsaquo;', __( 'Next', 'zzalgun-guestbook' ), __( 'Next page', 'zzalgun-guestbook' ) );
		$items[] = zzalgun_gbook_pagination_link( zzalgun_gbook_page_url( $total ), 'last', '&raquo;', __( 'Last', 'zzalgun-guestbook' ), __( 'Last page', 'zzalgun-guestbook' ) );
	}

	$html = $nav_open . '<ul class="zzalgun-gbook-pages">' . implode( '', $items ) . '</ul>';
	if ( $capped && $page === $total ) {
		$html .= '<p class="zzalgun-gbook-pagination-note">' . esc_html__( 'Older messages beyond this page cannot be displayed.', 'zzalgun-guestbook' ) . '</p>';
	}

	return $html . '</nav>';
}

/**
 * 페이지 이동 링크 하나 (처음·이전·다음·마지막). 좁은 화면에서는 기호만 보이고, 이름은 보조기기에 그대로 전달됩니다.
 *
 * @param string $url    이동 주소 (이스케이프 전). 빈 값이면 아무것도 출력하지 않습니다.
 * @param string $type   first / prev / next / last.
 * @param string $symbol 고정 HTML 엔터티.
 * @param string $text   화면 표시 이름.
 * @param string $label  접근성 이름.
 * @return string
 */
function zzalgun_gbook_pagination_link( $url, $type, $symbol, $text, $label ) {
	if ( '' === $url ) {
		return '';
	}

	$symbol = in_array( $symbol, array( '&laquo;', '&lsaquo;', '&rsaquo;', '&raquo;' ), true ) ? $symbol : '';
	$rel    = ( 'prev' === $type || 'next' === $type ) ? ' rel="' . $type . '"' : '';
	$before = ( 'first' === $type || 'prev' === $type );

	$html  = '<li><a class="zzalgun-gbook-' . esc_attr( $type ) . '"' . $rel . ' href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $label ) . '">';
	$html .= $before ? '<span class="zzalgun-gbook-page-symbol" aria-hidden="true">' . $symbol . '</span>' : '';
	$html .= '<span class="zzalgun-gbook-page-text">' . esc_html( $text ) . '</span>';
	$html .= $before ? '' : '<span class="zzalgun-gbook-page-symbol" aria-hidden="true">' . $symbol . '</span>';

	return $html . '</a></li>';
}

/**
 * UTC 작성 시각을 사이트 시간대 표시값으로 바꿉니다 (B.1.4).
 *
 * @param string $created_at UTC DATETIME (Y-m-d H:i:s).
 * @return array|null array( 'iso' => ISO 8601 UTC, 'display' => 사이트 형식 ). 잘못된 값이면 null.
 */
function zzalgun_gbook_format_date( $created_at ) {
	if ( ! is_string( $created_at ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $created_at ) ) {
		return null;
	}

	$datetime = date_create_immutable_from_format( 'Y-m-d H:i:s', $created_at, new DateTimeZone( 'UTC' ) );

	// 2026-02-31 같은 넘침 값은 형식은 맞아도 거부합니다.
	if ( false === $datetime || $datetime->format( 'Y-m-d H:i:s' ) !== $created_at ) {
		return null;
	}

	// 날짜 부분만 설정에 따릅니다 (v1.1.0). 시각은 이전처럼 WordPress 시간 형식으로 붙입니다. 'wp'는 이전 표시와 같습니다.
	$date_format = ZZALGUN_GBOOK_DATE_FORMATS[ zzalgun_gbook_get_date_format_key() ];
	if ( '' === $date_format ) {
		$date_format = (string) get_option( 'date_format' );
	}

	$format = trim( $date_format . ' ' . get_option( 'time_format' ) );
	if ( '' === $format ) {
		$format = 'Y-m-d H:i';
	}

	return array(
		'iso'     => $datetime->format( 'Y-m-d\TH:i:s\Z' ),
		'display' => wp_date( $format, $datetime->getTimestamp() ),
	);
}

/**
 * 페이지 이동 링크 주소를 돌려줍니다.
 *
 * 현재 글의 고유주소(get_permalink)를 기준으로 하며, 요청 주소나 사용자 입력을 쓰지 않습니다.
 * 1페이지는 페이지 파라미터를 제거한 주소입니다. 기준 주소를 얻을 수 없으면 빈 문자열입니다.
 *
 * @param int $page 이동할 페이지 번호.
 * @return string 이스케이프 전 URL 또는 빈 문자열.
 */
function zzalgun_gbook_page_url( $page ) {
	$base = get_permalink();

	if ( ! is_string( $base ) || '' === $base ) {
		return '';
	}

	if ( $page <= 1 ) {
		return remove_query_arg( ZZALGUN_GBOOK_PAGE_PARAM, $base );
	}

	return add_query_arg( ZZALGUN_GBOOK_PAGE_PARAM, (int) $page, $base );
}

/**
 * 공개 방명록 스타일(assets/css/frontend.css)을 한 번 등록합니다.
 *
 * 방명록 Page 요청에서는 wp_enqueue_scripts 단계에서 미리 등록하고(zzalgun_gbook_enqueue_public_assets),
 * 그 밖의 경우 숏코드 렌더링 때 등록합니다. 같은 요청에서 두 번 이상 등록하지 않습니다.
 * "페이지 제목 숨기기"가 켜져 있으면 클래식 테마용 범위 한정 규칙(해당 Page의 #post-ID 안의 제목만)을 덧붙입니다.
 *
 * @return void
 */
function zzalgun_gbook_enqueue_styles() {
	static $done = false;

	if ( $done ) {
		return;
	}
	$done = true;

	wp_enqueue_style( 'zzalgun-gbook', zzalgun_gbook_asset_url( 'assets/css/frontend.css' ), array(), zzalgun_gbook_asset_version( 'assets/css/frontend.css' ) );

	$page = zzalgun_gbook_get_submission_post();
	if ( null !== $page && zzalgun_gbook_get_display_flag( 'hide_page_title' ) ) {
		$scope  = 'body.zzalgun-gbook-hide-page-title #post-' . (int) $page->ID;
		$hidden = 'position:absolute!important;width:1px!important;height:1px!important;margin:-1px!important;padding:0!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important;border:0!important';
		wp_add_inline_style( 'zzalgun-gbook', $scope . ' .entry-title,' . $scope . ' .page-title{' . $hidden . '}' );
	}
}

/**
 * 방명록 Page 요청이면 공개 스타일을 head에서 미리 불러옵니다 (wp_enqueue_scripts).
 *
 * @return void
 */
function zzalgun_gbook_enqueue_public_assets() {
	if ( null !== zzalgun_gbook_get_submission_post() ) {
		zzalgun_gbook_enqueue_styles();
	}
}

/**
 * 방명록 Page에 플러그인 전용 body class를 붙입니다. 제목 숨기기가 켜져 있을 때만 숨김용 class를 추가합니다.
 *
 * @param array $classes body class 목록.
 * @return array
 */
function zzalgun_gbook_body_class( $classes ) {
	if ( null !== zzalgun_gbook_get_submission_post() ) {
		$classes[] = 'zzalgun-gbook-page';
		if ( zzalgun_gbook_get_display_flag( 'hide_page_title' ) ) {
			$classes[] = 'zzalgun-gbook-hide-page-title';
		}
	}

	return $classes;
}

/**
 * 블록 테마: 방명록 Page 자신의 제목 블록(core/post-title)만 시각적으로 숨깁니다 (스크린리더용으로는 남김).
 *
 * 블록 문맥의 postId가 현재 방명록 Page와 같고 Query Loop 안이 아닐 때만 적용합니다.
 * 다른 글의 제목, Query Loop, 메뉴, 사이트 제목, 문서 제목(SEO)은 바꾸지 않으며, 제목 자체는 DB에서 바꾸지 않습니다.
 *
 * @param string        $block_content 블록 HTML.
 * @param array         $block         블록 정보.
 * @param WP_Block|null $instance      블록 인스턴스.
 * @return string
 */
function zzalgun_gbook_filter_post_title_block( $block_content, $block, $instance = null ) {
	if ( ! is_string( $block_content ) || '' === $block_content || ! zzalgun_gbook_get_display_flag( 'hide_page_title' ) ) {
		return $block_content;
	}

	$page = zzalgun_gbook_get_submission_post();
	if ( null === $page || ! ( $instance instanceof WP_Block ) || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
		return $block_content;
	}

	$context = is_array( $instance->context ) ? $instance->context : array();
	if ( ! isset( $context['postId'] ) || (int) $context['postId'] !== (int) $page->ID || isset( $context['queryId'] ) ) {
		return $block_content;
	}

	$tags = new WP_HTML_Tag_Processor( $block_content );
	if ( ! $tags->next_tag() ) {
		return $block_content;
	}
	$tags->add_class( 'zzalgun-gbook-title-hidden' );

	return $tags->get_updated_html();
}

/**
 * 공개 방명록 하단 브랜드 링크. "플러그인 브랜드 표시"를 켰을 때만 출력합니다 (기본 꺼짐).
 *
 * @return string
 */
function zzalgun_gbook_render_credit() {
	if ( ! zzalgun_gbook_get_display_flag( 'show_credit' ) ) {
		return '';
	}

	return '<p class="zzalgun-gbook-credit"><a href="' . esc_url( 'https://www.zzalgun.com/' ) . '" target="_blank" rel="noopener noreferrer">ZZALGUN Guestbook</a></p>';
}

/**
 * 작성 폼 HTML (STEP 5-C). 같은 페이지 고유주소로 POST하며 처리는 template_redirect에서 합니다.
 *
 * 실패한 요청에서는 같은 요청의 결과 상태로 오류 안내와 입력값(이름 esc_attr, 내용 esc_textarea)을 다시 보여 주고,
 * 새 작성 시간 토큰을 발급합니다. 토큰은 서명된 값이며 숨김 필드로만 전달합니다 (비밀값 아님, C.3.3).
 *
 * @param int     $instance 같은 페이지 안에서의 숏코드 순번 (id 중복 방지).
 * @param WP_Post $post     등록 대상 글.
 * @return string
 */
function zzalgun_gbook_render_form( $instance, $post ) {
	$state   = zzalgun_gbook_submission_state();
	$suffix  = '-' . (int) $instance;
	$name_id = 'zzalgun-gbook-name' . $suffix;
	$text_id = 'zzalgun-gbook-content' . $suffix;
	$trap_id = 'zzalgun-gbook-trap' . $suffix;

	$html = '<div class="zzalgun-gbook-form">';

	// PRG 뒤 GET: 서명·DB 상태를 확인한 등록 결과만 안내합니다 (같은 요청의 결과가 없을 때).
	if ( '' === $state['status'] ) {
		$posted = zzalgun_gbook_posted_notice_kind( (int) $post->ID );
		if ( '' !== $posted ) {
			$state['status']   = 'success';
			$state['messages'] = array( zzalgun_gbook_posted_message( $posted ) );
		}
	}

	if ( 'success' === $state['status'] ) {
		$html .= '<div class="zzalgun-gbook-success" role="status">';
		foreach ( $state['messages'] as $message ) {
			$html .= '<p>' . esc_html( $message ) . '</p>';
		}
		$html .= '</div>';
	} elseif ( 'error' === $state['status'] ) {
		$html .= '<div class="zzalgun-gbook-alert" role="alert">';
		foreach ( $state['messages'] as $message ) {
			$html .= '<p>' . esc_html( $message ) . '</p>';
		}
		$html .= '</div>';
	}

	$html .= '<form class="zzalgun-gbook-form-el" method="post" action="' . esc_url( get_permalink( $post ) ) . '">';
	$html .= '<fieldset class="zzalgun-gbook-fieldset">';
	$html .= '<legend class="zzalgun-gbook-legend">' . esc_html__( 'Leave a message', 'zzalgun-guestbook' ) . '</legend>';
	$html .= '<p class="zzalgun-gbook-intro">' . esc_html__( 'Share a short note.', 'zzalgun-guestbook' ) . '</p>';
	$html .= '<p class="zzalgun-gbook-field"><label class="zzalgun-gbook-label" for="' . esc_attr( $name_id ) . '">' . esc_html__( 'Name', 'zzalgun-guestbook' ) . '</label>';
	$html .= '<input type="text" class="zzalgun-gbook-input" id="' . esc_attr( $name_id ) . '" name="zzalgun_gbook_name" maxlength="30" required placeholder="' . esc_attr__( 'Your name', 'zzalgun-guestbook' ) . '" value="' . esc_attr( $state['values']['name'] ) . '"' . ( $state['invalid']['name'] ? ' aria-invalid="true"' : '' ) . '></p>';
	$html .= '<p class="zzalgun-gbook-field"><label class="zzalgun-gbook-label" for="' . esc_attr( $text_id ) . '">' . esc_html__( 'Message', 'zzalgun-guestbook' ) . '</label>';
	$html .= '<textarea class="zzalgun-gbook-textarea" id="' . esc_attr( $text_id ) . '" name="zzalgun_gbook_content" rows="5" maxlength="1000" required placeholder="' . esc_attr__( 'Write your message', 'zzalgun-guestbook' ) . '"' . ( $state['invalid']['content'] ? ' aria-invalid="true"' : '' ) . '>' . esc_textarea( $state['values']['content'] ) . '</textarea></p>';
	// 게시 방식 안내 (v1.1.0)와 공개 게시 안내 (GBOOK-36): 개인정보·민감 정보를 넣지 않도록 알립니다.
	if ( 'approval' === zzalgun_gbook_get_publish_mode() ) {
		$html .= '<p class="zzalgun-gbook-mode-note zzalgun-gbook-mode-approval">' . esc_html__( 'Messages are shown after an administrator reviews them.', 'zzalgun-guestbook' ) . '</p>';
	} else {
		$html .= '<p class="zzalgun-gbook-mode-note zzalgun-gbook-mode-immediate">' . esc_html__( 'Messages are shown as soon as they are submitted.', 'zzalgun-guestbook' ) . '</p>';
	}
	$html .= '<p class="zzalgun-gbook-privacy-note">' . esc_html__( 'Your name and message may be shown publicly. Please do not enter personal or sensitive information.', 'zzalgun-guestbook' ) . '</p>';
	// Honeypot (C.3.2): 화면 밖 배치, 보조기기·키보드에서 제외, 자동완성 유발 이름 사용 안 함.
	$html .= '<div class="zzalgun-gbook-hp" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;">';
	$html .= '<label for="' . esc_attr( $trap_id ) . '">' . esc_html__( 'Leave this field empty', 'zzalgun-guestbook' ) . '</label>';
	$html .= '<input type="text" id="' . esc_attr( $trap_id ) . '" name="zzalgun_gbook_trap" value="" tabindex="-1" autocomplete="off">';
	$html .= '</div>';
	$html .= '<input type="hidden" name="zzalgun_gbook_action" value="' . esc_attr( ZZALGUN_GBOOK_ACTION_SUBMIT ) . '">';
	$html .= '<input type="hidden" name="zzalgun_gbook_form_token" value="' . esc_attr( zzalgun_gbook_create_form_token( $post->ID ) ) . '">';
	// WordPress nonce (v1.1.1): 이 Page에 묶인 값 1개만 넣고 referer 필드는 넣지 않습니다. 서명 토큰과 스팸 방지를 대신하지 않습니다.
	// 같은 Page에 숏코드가 여러 개여도 HTML id가 겹치지 않도록 id 없이 숨김 필드로 출력합니다 (wp_nonce_field()는 name과 같은 id를 붙임).
	$html .= '<input type="hidden" name="' . esc_attr( ZZALGUN_GBOOK_NONCE_FIELD ) . '" value="' . esc_attr( wp_create_nonce( zzalgun_gbook_submit_nonce_action( $post->ID ) ) ) . '">';
	// 선택형 Turnstile 위젯 (켜져 있을 때만, 내용 입력과 등록 버튼 사이).
	$html .= zzalgun_gbook_turnstile_widget_html();
	$html .= '<p class="zzalgun-gbook-actions"><button type="submit" class="zzalgun-gbook-submit">' . esc_html__( 'Submit', 'zzalgun-guestbook' ) . '</button></p>';
	$html .= '</fieldset>';
	$html .= '</form>';
	$html .= '</div>';

	return $html;
}

/**
 * 방명록 본체를 출력해도 되는 문맥인지 확인합니다 (GBOOK-33: Page 전용).
 *
 * 공개 Page 단일 화면에서, 그 Page 자신의 본문을 the_content 필터로 렌더링하는 중일 때만 허용합니다.
 * 같은 화면의 위젯·템플릿·다른 글 본문에서 실행된 숏코드는 허용하지 않습니다.
 *
 * @param WP_Post|null $page zzalgun_gbook_get_submission_post() 결과.
 * @return bool
 */
function zzalgun_gbook_is_page_body_context( $page ) {
	if ( ! ( $page instanceof WP_Post ) || ! doing_filter( 'the_content' ) ) {
		return false;
	}

	$current = get_post();

	return $current instanceof WP_Post && (int) $current->ID === (int) $page->ID;
}

/**
 * [zzalgun_guestbook] 숏코드 콜백. HTML 문자열을 돌려주며 직접 출력하지 않습니다.
 *
 * 공개 Page 본문에서만 등록 양식과 목록을 출력합니다. 그 밖의 위치에서는 아무것도 출력하지 않으며,
 * 글을 편집할 수 있는 사용자에게만 안내 문구를 보여 줍니다.
 *
 * @param array|string $atts 숏코드 속성 (사용하지 않음).
 * @return string
 */
function zzalgun_gbook_render_shortcode( $atts = array() ) {
	static $instance = 0;

	$form_post = zzalgun_gbook_get_submission_post();

	if ( ! zzalgun_gbook_is_page_body_context( $form_post ) ) {
		if ( current_user_can( 'edit_posts' ) ) {
			return '<p class="zzalgun-gbook-unsupported">' . esc_html__( 'The guestbook is shown only in the content of a published page. It is not shown in posts, widgets or other places.', 'zzalgun-guestbook' ) . '</p>';
		}
		return '';
	}

	++$instance;

	zzalgun_gbook_enqueue_styles();

	$per_page = zzalgun_gbook_get_per_page();
	$page     = zzalgun_gbook_get_current_page( $per_page );
	$result   = zzalgun_gbook_get_public_entries( $page, $per_page );

	$html  = '<section class="zzalgun-gbook" aria-label="' . esc_attr__( 'Guestbook', 'zzalgun-guestbook' ) . '">';
	$html .= zzalgun_gbook_render_form( $instance, $form_post );

	if ( ! $result['ok'] ) {
		$html .= '<p class="zzalgun-gbook-message zzalgun-gbook-error">' . esc_html__( 'The guestbook could not be loaded. Please try again later.', 'zzalgun-guestbook' ) . '</p>';
		$html .= zzalgun_gbook_render_credit() . '</section>';
		return $html;
	}

	if ( ! empty( $result['out_of_range'] ) ) {
		$html .= '<p class="zzalgun-gbook-message zzalgun-gbook-out-of-range">' . esc_html__( 'The requested page is outside the range that can be displayed.', 'zzalgun-guestbook' ) . '</p>';
		$first = zzalgun_gbook_page_url( 1 );
		if ( '' !== $first ) {
			$html .= '<nav class="zzalgun-gbook-pagination" aria-label="' . esc_attr__( 'Guestbook pages', 'zzalgun-guestbook' ) . '">';
			$html .= '<a class="zzalgun-gbook-first" href="' . esc_url( $first ) . '">' . esc_html__( 'Go to the first page', 'zzalgun-guestbook' ) . '</a>';
			$html .= '</nav>';
		}
		$html .= zzalgun_gbook_render_credit() . '</section>';
		return $html;
	}

	if ( empty( $result['entries'] ) ) {
		if ( $page > 1 ) {
			$html .= '<p class="zzalgun-gbook-message zzalgun-gbook-empty">' . esc_html__( 'There are no messages on this page.', 'zzalgun-guestbook' ) . '</p>';
			$first = zzalgun_gbook_page_url( 1 );
			if ( '' !== $first ) {
				$html .= '<nav class="zzalgun-gbook-pagination" aria-label="' . esc_attr__( 'Guestbook pages', 'zzalgun-guestbook' ) . '">';
				$html .= '<a class="zzalgun-gbook-first" href="' . esc_url( $first ) . '">' . esc_html__( 'Go to the first page', 'zzalgun-guestbook' ) . '</a>';
				$html .= '</nav>';
			}
		} else {
			$html .= '<p class="zzalgun-gbook-message zzalgun-gbook-empty">' . esc_html__( 'No messages yet.', 'zzalgun-guestbook' ) . '</p>';
		}
		$html .= zzalgun_gbook_render_credit() . '</section>';
		return $html;
	}

	$html .= '<ol class="zzalgun-gbook-list">';
	foreach ( $result['entries'] as $entry ) {
		$name    = isset( $entry['name'] ) ? (string) $entry['name'] : '';
		$content = isset( $entry['content'] ) ? (string) $entry['content'] : '';
		$date    = zzalgun_gbook_format_date( isset( $entry['created_at'] ) ? $entry['created_at'] : '' );

		$html .= '<li class="zzalgun-gbook-entry">';
		$html .= '<p class="zzalgun-gbook-meta"><span class="zzalgun-gbook-name">' . esc_html( $name ) . '</span>';
		if ( null !== $date ) {
			$html .= '<time class="zzalgun-gbook-date" datetime="' . esc_attr( $date['iso'] ) . '">' . esc_html( $date['display'] ) . '</time>';
		}
		$html .= '</p>';
		$html .= '<div class="zzalgun-gbook-content">' . nl2br( esc_html( $content ) ) . '</div>';
		$html .= '</li>';
	}
	$html .= '</ol>';

	// 숫자형 페이지 이동 (v1.1.0). 조회 가능한 마지막 페이지(intdiv( MAX_OFFSET, per_page ) + 1) 너머로는 연결하지 않습니다.
	$html .= zzalgun_gbook_render_pagination( $page, $per_page, $result['has_more'] );

	$html .= zzalgun_gbook_render_credit() . '</section>';

	return $html;
}

/**
 * 방명록 본체가 있는 공개 Page 응답을 동적 페이지로 표시합니다 (template_redirect 1, GBOOK-40).
 *
 * 메인 쿼리가 정해진 뒤, 출력 전에 실행됩니다. 방명록 목록·작성 시간 토큰·nonce·결과 안내가 요청마다 달라질 수 있으므로
 * 페이지 캐시 플러그인이 이 응답을 저장하지 않도록 DONOTCACHEPAGE(WP Super Cache·W3 Total Cache 등이 지원)를
 * 정의하고 nocache_headers()를 보냅니다. 이미 정의된 상수는 바꾸지 않습니다.
 * WordPress보다 먼저 응답하는 캐시(이미 만들어진 정적 캐시 파일, CDN·호스팅 캐시)에는 영향을 줄 수 없습니다.
 *
 * @return void
 */
function zzalgun_gbook_mark_dynamic_page() {
	if ( null === zzalgun_gbook_get_submission_post() ) {
		return;
	}

	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- DONOTCACHEPAGE is the shared flag that page cache plugins read; it must use this exact name.
		define( 'DONOTCACHEPAGE', true );
	}
	if ( ! headers_sent() ) {
		nocache_headers();
	}
}

/**
 * 방명록·최근 방명록 숏코드가 본문에 있는 공개 글·Page의 캐시 무효화 신호를 보냅니다 (GBOOK-37, GBOOK-40).
 *
 * 실제로 바뀐 경우(등록 성공, 공개·비공개 전환·삭제 성공, 설정 변경)에만 호출합니다. 각 글에 clean_post_cache()를
 * 호출하면 WordPress 객체 캐시의 해당 항목이 비워지고, 이 액션을 듣는 페이지 캐시(WP Super Cache 등)가
 * 글 수정 때와 같은 범위로 해당 페이지 캐시를 지웁니다. 사이트 전체 캐시를 지우지 않으며, 캐시 파일을 직접 다루지 않습니다.
 * 최근 방명록 위젯이 놓인 다른 화면(사이드바 등)은 대상이 아닙니다.
 *
 * @return void
 */
function zzalgun_gbook_clean_page_caches() {
	$posts = get_posts(
		array(
			'post_type'      => array( 'page', 'post' ),
			'post_status'    => 'publish',
			'posts_per_page' => 200,
			'no_found_rows'  => true,
			's'              => '[zzalgun_guestbook',
			'search_columns' => array( 'post_content' ),
		)
	);

	foreach ( (array) $posts as $post ) {
		if ( $post instanceof WP_Post && ( has_shortcode( $post->post_content, 'zzalgun_guestbook' ) || has_shortcode( $post->post_content, 'zzalgun_guestbook_recent' ) ) ) {
			clean_post_cache( $post );
		}
	}
}
