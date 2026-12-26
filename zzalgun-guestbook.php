<?php
/**
 * Plugin Name:       ZZALGUN Guestbook
 * Plugin URI:        https://www.zzalgun.com/projects/guestbook/
 * Description:       A free, lightweight WordPress guestbook plugin designed for easy setup, convenient management, and security.
 * Version:           1.1.2
 * Requires at least: 7.1
 * Requires PHP:      8.4
 * Author:            ZZALGUN
 * Author URI:        https://www.zzalgun.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       zzalgun-guestbook
 *
 * @package ZZALGUN_Guestbook
 */

/*
 * ZZALGUN Guestbook
 * Designed & Developed by ZZALGUN
 * Copyright (C) 2026 ZZALGUN
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Website: https://www.zzalgun.com/
 * Plugin: https://www.zzalgun.com/projects/guestbook/
 *
 * This program is free software; you can redistribute it and/or modify it under the terms of
 * the GNU General Public License as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version. See LICENSE for the full license text.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// 플러그인 버전. 헤더의 Version 값과 같아야 합니다. DB 스키마 버전과는 별개입니다.
define( 'ZZALGUN_GBOOK_VERSION', '1.1.2' );

// DB 스키마 버전. 테이블 정의(B.1.2)가 바뀔 때만 올립니다.
define( 'ZZALGUN_GBOOK_DB_VERSION', '1' );

// 설치된 스키마 버전을 기록하는 옵션 이름.
define( 'ZZALGUN_GBOOK_DB_VERSION_OPTION', 'zzalgun_gbook_db_version' );

define( 'ZZALGUN_GBOOK_FILE', __FILE__ );
define( 'ZZALGUN_GBOOK_DIR', plugin_dir_path( __FILE__ ) );

require_once ZZALGUN_GBOOK_DIR . 'includes/db.php';
require_once ZZALGUN_GBOOK_DIR . 'includes/security.php';
require_once ZZALGUN_GBOOK_DIR . 'includes/turnstile.php';
require_once ZZALGUN_GBOOK_DIR . 'includes/submission.php';
require_once ZZALGUN_GBOOK_DIR . 'includes/frontend.php';
require_once ZZALGUN_GBOOK_DIR . 'includes/widget.php';

// 번역: 플러그인에 번역 파일을 넣지 않고 직접 불러오지도 않습니다 (v1.1.1). WordPress가 Text Domain(zzalgun-guestbook)의
// 첫 번역 호출 때 공식 언어 팩(wp-content/languages/plugins)을 자동으로 불러오며, 언어는 WordPress의 사이트·사용자 언어를 따릅니다.

// 비회원 글 등록: 숏코드가 있는 같은 페이지로 온 등록 POST만 출력 전에 처리합니다 (canonical 리다이렉트보다 먼저).
add_action( 'template_redirect', 'zzalgun_gbook_handle_submission', 5 );

// 방명록 본체 Page 응답은 페이지 캐시에 저장하지 않도록 표시합니다 (DONOTCACHEPAGE, nocache_headers, GBOOK-40).
add_action( 'template_redirect', 'zzalgun_gbook_mark_dynamic_page', 1 );

// 방명록 숏코드 (공개 Page 본문 전용). 숏코드가 있는 콘텐츠를 렌더링할 때만 조회·스타일 등록이 일어납니다.
add_shortcode( 'zzalgun_guestbook', 'zzalgun_gbook_render_shortcode' );

// 최근 방명록: 블록 테마·본문용 숏코드와 클래식 위젯 (같은 렌더링 함수 사용).
add_shortcode( 'zzalgun_guestbook_recent', 'zzalgun_gbook_render_recent_shortcode' );
add_action( 'widgets_init', 'zzalgun_gbook_register_widgets' );

// 공개 화면 스타일은 필요한 요청에서만 head에 미리 불러오고, 그 밖에는 렌더링 때 불러옵니다 (GBOOK-34).
add_action( 'wp_enqueue_scripts', 'zzalgun_gbook_enqueue_public_assets' );
add_action( 'wp_enqueue_scripts', 'zzalgun_gbook_enqueue_recent_assets' );

// 선택형 Cloudflare Turnstile: 켜져 있고 방명록 본체 Page 요청일 때만 공식 스크립트를 불러옵니다 (GBOOK-35).
add_action( 'wp_enqueue_scripts', 'zzalgun_gbook_turnstile_enqueue_assets' );

// 방명록 Page 전용 body class와, "페이지 제목 숨기기"를 켰을 때 그 Page 자신의 제목 블록만 숨김 (GBOOK-34).
add_filter( 'body_class', 'zzalgun_gbook_body_class' );
add_filter( 'render_block_core/post-title', 'zzalgun_gbook_filter_post_title_block', 10, 3 );

// 활성화 훅은 메인 파일이 로드될 때 등록해야 합니다. 파일 로드만으로는 테이블을 만들지 않습니다.
register_activation_hook( ZZALGUN_GBOOK_FILE, 'zzalgun_gbook_activate' );

// 플러그인 파일 교체(업데이트) 후의 스키마 확인은 관리자 요청에서만 합니다.
// 관리자 화면(ZZALGUN 메뉴·방명록 관리·설정)도 관리자 요청(admin-post.php, options.php 포함)에서만 불러옵니다 (B.14.12).
if ( is_admin() ) {
	add_action( 'admin_init', 'zzalgun_gbook_maybe_upgrade_schema' );

	require_once ZZALGUN_GBOOK_DIR . 'includes/privacy.php';
	require_once ZZALGUN_GBOOK_DIR . 'includes/admin.php';
	add_action( 'plugins_loaded', 'zzalgun_gbook_admin_bootstrap' );
}
