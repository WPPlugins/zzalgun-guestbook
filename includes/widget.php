<?php
/**
 * ZZALGUN Guestbook
 * Designed & Developed by ZZALGUN
 * Copyright (C) 2026 ZZALGUN
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Website: https://www.zzalgun.com/
 * Plugin: https://www.zzalgun.com/projects/guestbook/
 *
 * 최근 방명록: 클래식 위젯(ZZALGUN Recent Guestbook)과 [zzalgun_guestbook_recent] 숏코드 (GBOOK-33).
 *
 * - 위젯과 숏코드는 같은 렌더링 함수를 씁니다.
 * - 공개 글(status = 1)만 id 최신순으로 표시 개수(3 / 5 / 10)만큼 조회합니다. COUNT·영속 캐시는 없습니다.
 * - 글쓰기·전체 목록·댓글 기능은 없습니다. 외부 서비스 호출도 없습니다.
 * - "방명록 바로가기"는 [zzalgun_guestbook]이 있는 공개 Page일 때만 출력합니다.
 *
 * @package ZZALGUN_Guestbook
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 최근 방명록 표시 개수 허용값.
 *
 * @return array
 */
function zzalgun_gbook_recent_count_options() {
	return array( 3, 5, 10 );
}

/**
 * 일반 텍스트 미리보기. 줄바꿈을 공백으로 바꾸고 문자 단위로 자릅니다 (UTF-8 바이트를 자르지 않음).
 *
 * @param string $text   원문.
 * @param int    $length 최대 문자 수.
 * @return string 이스케이프 전 문자열.
 */
function zzalgun_gbook_excerpt( $text, $length ) {
	$text = preg_replace( '/\s+/u', ' ', (string) $text );
	$text = is_string( $text ) ? trim( $text ) : '';

	if ( mb_strlen( $text, 'UTF-8' ) <= $length ) {
		return $text;
	}

	return rtrim( mb_substr( $text, 0, $length, 'UTF-8' ) ) . '…';
}

/**
 * 연결할 방명록 Page의 고유주소. [zzalgun_guestbook]이 본문에 있는 공개 Page(비밀번호 보호 아님)만 인정합니다.
 *
 * @param int $page_id Page ID.
 * @return string 이스케이프 전 URL 또는 빈 문자열.
 */
function zzalgun_gbook_recent_page_url( $page_id ) {
	$page_id = (int) $page_id;
	if ( $page_id < 1 ) {
		return '';
	}

	$page = get_post( $page_id );
	if ( ! ( $page instanceof WP_Post ) || 'page' !== $page->post_type || 'publish' !== $page->post_status || '' !== $page->post_password ) {
		return '';
	}
	if ( ! has_shortcode( $page->post_content, 'zzalgun_guestbook' ) ) {
		return '';
	}

	$url = get_permalink( $page );

	return is_string( $url ) ? $url : '';
}

/**
 * 연결 후보 Page 목록 ([zzalgun_guestbook]이 있는 공개 Page).
 *
 * @return array Page ID => 제목.
 */
function zzalgun_gbook_recent_page_choices() {
	$choices = array();
	$pages   = get_pages(
		array(
			'post_status' => 'publish',
			'sort_column' => 'post_title',
		)
	);

	foreach ( (array) $pages as $page ) {
		if ( $page instanceof WP_Post && '' === $page->post_password && has_shortcode( $page->post_content, 'zzalgun_guestbook' ) ) {
			$title                      = get_the_title( $page );
			$choices[ (int) $page->ID ] = '' !== $title ? $title : '#' . (int) $page->ID;
		}
	}

	return $choices;
}

/**
 * 설정값을 정제합니다. 잘못된 값은 안전한 기본값입니다.
 *
 * @param array $raw 원본 설정.
 * @return array { title, count, show_author, show_date, show_excerpt, page_id }
 */
function zzalgun_gbook_recent_normalize( $raw ) {
	$raw   = is_array( $raw ) ? $raw : array();
	$count = isset( $raw['count'] ) ? (int) $raw['count'] : 5;

	$settings = array(
		'title'        => isset( $raw['title'] ) && is_string( $raw['title'] ) ? sanitize_text_field( $raw['title'] ) : '',
		'count'        => in_array( $count, zzalgun_gbook_recent_count_options(), true ) ? $count : 5,
		'show_author'  => ! isset( $raw['show_author'] ) || ! empty( $raw['show_author'] ),
		'show_date'    => ! isset( $raw['show_date'] ) || ! empty( $raw['show_date'] ),
		'show_excerpt' => ! isset( $raw['show_excerpt'] ) || ! empty( $raw['show_excerpt'] ),
		'page_id'      => isset( $raw['page_id'] ) ? max( 0, (int) $raw['page_id'] ) : 0,
	);

	// 세 항목이 모두 꺼져 있으면 표시할 내용이 없으므로 본문 미리보기를 보여 줍니다.
	if ( ! $settings['show_author'] && ! $settings['show_date'] && ! $settings['show_excerpt'] ) {
		$settings['show_excerpt'] = true;
	}

	return $settings;
}

/**
 * 공개 글을 최신순으로 조회합니다 (status = 1, 최대 10건).
 *
 * @param int $count 3 / 5 / 10.
 * @return array|null 행 목록. 오류이면 null.
 */
function zzalgun_gbook_get_recent_entries( $count ) {
	global $wpdb;

	$count = in_array( (int) $count, zzalgun_gbook_recent_count_options(), true ) ? (int) $count : 5;
	$table = zzalgun_gbook_table_name();
	$rows  = null;

	$show_errors = $wpdb->hide_errors();

	// 제3자 코드가 예외를 던져도 이전 오류 표시 상태를 복원합니다. 예외는 그대로 전파됩니다.
	try {
		// 테이블 이름은 고정 값이며, 값은 %d로 넣습니다.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, content, created_at FROM %i WHERE status = 1 ORDER BY id DESC LIMIT %d', $table, $count ), ARRAY_A );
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
 * 최근 방명록 스타일(assets/css/recent.css)을 한 번 등록합니다. 테마 글꼴·색상을 상속합니다.
 *
 * @return void
 */
function zzalgun_gbook_enqueue_recent_styles() {
	static $done = false;

	if ( $done ) {
		return;
	}
	$done = true;

	wp_enqueue_style( 'zzalgun-gbook-recent', zzalgun_gbook_asset_url( 'assets/css/recent.css' ), array(), zzalgun_gbook_asset_version( 'assets/css/recent.css' ) );
}

/**
 * 위젯이 활성화되어 있거나 현재 글 본문에 최근 방명록 숏코드가 있으면 head에서 미리 스타일을 불러옵니다 (wp_enqueue_scripts).
 * 그 밖의 위치(템플릿 등)는 렌더링 때 등록합니다.
 *
 * @return void
 */
function zzalgun_gbook_enqueue_recent_assets() {
	$queried = is_singular() ? get_queried_object() : null;

	if ( is_active_widget( false, false, 'zzalgun_gbook_recent', true )
		|| ( $queried instanceof WP_Post && has_shortcode( $queried->post_content, 'zzalgun_guestbook_recent' ) ) ) {
		zzalgun_gbook_enqueue_recent_styles();
	}
}

/**
 * 최근 방명록 목록 HTML (위젯·숏코드 공용, 제목 제외). 모든 값은 문맥에 맞게 이스케이프합니다.
 *
 * @param array $settings zzalgun_gbook_recent_normalize() 결과.
 * @return string
 */
function zzalgun_gbook_render_recent( $settings ) {
	zzalgun_gbook_enqueue_recent_styles();

	$rows = zzalgun_gbook_get_recent_entries( $settings['count'] );
	$html = '<div class="zzalgun-gbook-recent">';

	if ( null === $rows ) {
		$html .= '<p class="zzalgun-gbook-recent-empty">' . esc_html__( 'The guestbook could not be loaded. Please try again later.', 'zzalgun-guestbook' ) . '</p>';
	} elseif ( array() === $rows ) {
		$html .= '<p class="zzalgun-gbook-recent-empty">' . esc_html__( 'No messages yet.', 'zzalgun-guestbook' ) . '</p>';
	} else {
		$html .= '<ul class="zzalgun-gbook-recent-list">';
		foreach ( $rows as $row ) {
			$html .= '<li class="zzalgun-gbook-recent-item">';
			$date  = $settings['show_date'] ? zzalgun_gbook_format_date( isset( $row['created_at'] ) ? $row['created_at'] : '' ) : null;
			if ( $settings['show_author'] || null !== $date ) {
				$html .= '<div class="zzalgun-gbook-recent-head">';
				if ( $settings['show_author'] ) {
					$html .= '<span class="zzalgun-gbook-recent-name">' . esc_html( isset( $row['name'] ) ? (string) $row['name'] : '' ) . '</span>';
				}
				if ( null !== $date ) {
					$html .= '<time class="zzalgun-gbook-recent-date" datetime="' . esc_attr( $date['iso'] ) . '">' . esc_html( $date['display'] ) . '</time>';
				}
				$html .= '</div>';
			}
			if ( $settings['show_excerpt'] ) {
				$html .= '<p class="zzalgun-gbook-recent-excerpt">' . esc_html( zzalgun_gbook_excerpt( isset( $row['content'] ) ? (string) $row['content'] : '', 60 ) ) . '</p>';
			}
			$html .= '</li>';
		}
		$html .= '</ul>';
	}

	$url = zzalgun_gbook_recent_page_url( $settings['page_id'] );
	if ( '' !== $url ) {
		$html .= '<p class="zzalgun-gbook-recent-more"><a href="' . esc_url( $url ) . '">' . esc_html__( 'Go to the guestbook', 'zzalgun-guestbook' ) . '</a></p>';
	}

	$html .= '</div>';

	return $html;
}

/**
 * [zzalgun_guestbook_recent] 숏코드 (블록 테마·본문 어디서나 사용 가능).
 *
 * 속성: title(문자열, 생략 시 기본 제목, 빈 값이면 제목 없음), count(3 / 5 / 10), author·date·excerpt(yes / no),
 * page_id(방명록 Page ID). 잘못된 값은 기본값입니다.
 *
 * @param array|string $atts 숏코드 속성.
 * @return string
 */
function zzalgun_gbook_render_recent_shortcode( $atts = array() ) {
	$atts = is_array( $atts ) ? $atts : array();

	$bool = static function ( $key ) use ( $atts ) {
		if ( ! isset( $atts[ $key ] ) || ! is_string( $atts[ $key ] ) ) {
			return true;
		}
		return ! in_array( strtolower( trim( $atts[ $key ] ) ), array( 'no', '0', 'false', 'off' ), true );
	};

	$count = isset( $atts['count'] ) && is_string( $atts['count'] ) && in_array( trim( $atts['count'] ), array( '3', '5', '10' ), true ) ? (int) trim( $atts['count'] ) : 5;
	$page  = isset( $atts['page_id'] ) && is_string( $atts['page_id'] ) && 1 === preg_match( '/\A[1-9][0-9]{0,18}\z/', trim( $atts['page_id'] ) ) ? (int) trim( $atts['page_id'] ) : 0;

	$settings = zzalgun_gbook_recent_normalize(
		array(
			'count'        => $count,
			'show_author'  => $bool( 'author' ),
			'show_date'    => $bool( 'date' ),
			'show_excerpt' => $bool( 'excerpt' ),
			'page_id'      => $page,
		)
	);

	if ( array_key_exists( 'title', $atts ) ) {
		$title = is_string( $atts['title'] ) ? sanitize_text_field( $atts['title'] ) : '';
	} else {
		$title = __( 'Recent Guestbook', 'zzalgun-guestbook' );
	}

	$html = '<section class="zzalgun-gbook-recent-block"' . ( '' !== $title ? '' : ' aria-label="' . esc_attr__( 'Recent Guestbook', 'zzalgun-guestbook' ) . '"' ) . '>';
	if ( '' !== $title ) {
		$html .= '<h2 class="zzalgun-gbook-recent-title">' . esc_html( $title ) . '</h2>';
	}
	$html .= zzalgun_gbook_render_recent( $settings );
	$html .= '</section>';

	return $html;
}

/**
 * ZZALGUN Recent Guestbook 클래식 위젯.
 */
class Zzalgun_Gbook_Recent_Widget extends WP_Widget {

	/**
	 * 위젯 등록 정보.
	 */
	public function __construct() {
		parent::__construct(
			'zzalgun_gbook_recent',
			'ZZALGUN Recent Guestbook',
			array(
				'classname'                   => 'zzalgun-gbook-recent-widget',
				'description'                 => __( 'Shows the latest public guestbook entries.', 'zzalgun-guestbook' ),
				'customize_selective_refresh' => true,
			)
		);
	}

	/**
	 * 위젯 출력. before_widget 등 감싸는 HTML은 테마가 정한 값입니다.
	 *
	 * @param array $args     테마 위젯 영역 인자.
	 * @param array $instance 저장된 설정.
	 * @return void
	 */
	public function widget( $args, $instance ) {
		$settings = zzalgun_gbook_recent_normalize( $instance );
		$title    = '' !== $settings['title'] ? $settings['title'] : __( 'Recent Guestbook', 'zzalgun-guestbook' );
		$title    = apply_filters( 'widget_title', $title, $instance, $this->id_base );

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- 테마가 등록한 위젯 영역 HTML이며 목록 HTML은 렌더링 함수에서 이스케이프했습니다.
		echo isset( $args['before_widget'] ) ? $args['before_widget'] : '';
		if ( is_string( $title ) && '' !== $title ) {
			echo ( isset( $args['before_title'] ) ? $args['before_title'] : '' ) . esc_html( $title ) . ( isset( $args['after_title'] ) ? $args['after_title'] : '' );
		}
		echo zzalgun_gbook_render_recent( $settings );
		echo isset( $args['after_widget'] ) ? $args['after_widget'] : '';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * 위젯 설정 폼.
	 *
	 * @param array $instance 저장된 설정.
	 * @return string
	 */
	public function form( $instance ) {
		$settings = zzalgun_gbook_recent_normalize( $instance );
		$choices  = zzalgun_gbook_recent_page_choices();

		echo '<p><label for="' . esc_attr( $this->get_field_id( 'title' ) ) . '">' . esc_html__( 'Title:', 'zzalgun-guestbook' ) . '</label>';
		echo '<input class="widefat" type="text" id="' . esc_attr( $this->get_field_id( 'title' ) ) . '" name="' . esc_attr( $this->get_field_name( 'title' ) ) . '" value="' . esc_attr( $settings['title'] ) . '" placeholder="' . esc_attr__( 'Recent Guestbook', 'zzalgun-guestbook' ) . '"></p>';

		echo '<p><label for="' . esc_attr( $this->get_field_id( 'count' ) ) . '">' . esc_html__( 'Number of entries to show:', 'zzalgun-guestbook' ) . '</label> ';
		echo '<select id="' . esc_attr( $this->get_field_id( 'count' ) ) . '" name="' . esc_attr( $this->get_field_name( 'count' ) ) . '">';
		foreach ( zzalgun_gbook_recent_count_options() as $option ) {
			/* translators: %s: number of entries. */
			echo '<option value="' . esc_attr( (string) $option ) . '"' . selected( $settings['count'], $option, false ) . '>' . esc_html( sprintf( __( '%s entries', 'zzalgun-guestbook' ), number_format_i18n( $option ) ) ) . '</option>';
		}
		echo '</select></p>';

		$checks = array(
			'show_author'  => __( 'Show author', 'zzalgun-guestbook' ),
			'show_date'    => __( 'Show date', 'zzalgun-guestbook' ),
			'show_excerpt' => __( 'Show message preview', 'zzalgun-guestbook' ),
		);
		echo '<p>';
		foreach ( $checks as $key => $label ) {
			echo '<input type="checkbox" class="checkbox" id="' . esc_attr( $this->get_field_id( $key ) ) . '" name="' . esc_attr( $this->get_field_name( $key ) ) . '" value="1"' . checked( $settings[ $key ], true, false ) . '> ';
			echo '<label for="' . esc_attr( $this->get_field_id( $key ) ) . '">' . esc_html( $label ) . '</label><br>';
		}
		echo '</p>';

		echo '<p><label for="' . esc_attr( $this->get_field_id( 'page_id' ) ) . '">' . esc_html__( 'Guestbook page for the link:', 'zzalgun-guestbook' ) . '</label>';
		echo '<select class="widefat" id="' . esc_attr( $this->get_field_id( 'page_id' ) ) . '" name="' . esc_attr( $this->get_field_name( 'page_id' ) ) . '">';
		echo '<option value="0">' . esc_html__( 'No link', 'zzalgun-guestbook' ) . '</option>';
		foreach ( $choices as $id => $title ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $settings['page_id'], $id, false ) . '>' . esc_html( $title ) . '</option>';
		}
		echo '</select></p>';
		echo '<p class="description">' . esc_html__( 'Only published pages that contain the [zzalgun_guestbook] shortcode are listed.', 'zzalgun-guestbook' ) . '</p>';

		return '';
	}

	/**
	 * 설정 저장 전 정제. 연결 Page는 조건을 만족할 때만 저장합니다.
	 *
	 * @param array $new_instance 새 설정.
	 * @param array $old_instance 이전 설정.
	 * @return array
	 */
	public function update( $new_instance, $old_instance ) {
		$new_instance = is_array( $new_instance ) ? $new_instance : array();

		$settings = zzalgun_gbook_recent_normalize(
			array(
				'title'        => isset( $new_instance['title'] ) ? $new_instance['title'] : '',
				'count'        => isset( $new_instance['count'] ) ? $new_instance['count'] : 5,
				'show_author'  => ! empty( $new_instance['show_author'] ),
				'show_date'    => ! empty( $new_instance['show_date'] ),
				'show_excerpt' => ! empty( $new_instance['show_excerpt'] ),
				'page_id'      => isset( $new_instance['page_id'] ) ? $new_instance['page_id'] : 0,
			)
		);

		if ( '' === zzalgun_gbook_recent_page_url( $settings['page_id'] ) ) {
			$settings['page_id'] = 0;
		}

		return $settings;
	}
}

/**
 * 위젯 등록 (widgets_init).
 *
 * @return void
 */
function zzalgun_gbook_register_widgets() {
	register_widget( 'Zzalgun_Gbook_Recent_Widget' );
}
