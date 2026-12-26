<?php
/**
 * ZZALGUN Guestbook
 * Designed & Developed by ZZALGUN
 * Copyright (C) 2026 ZZALGUN
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Website: https://www.zzalgun.com/
 * Plugin: https://www.zzalgun.com/projects/guestbook/
 *
 * 개인정보 처리방침 가이드 제안 문구 (GBOOK-36). 관리자 요청에서만 불러옵니다.
 *
 * - wp_add_privacy_policy_content()로 "설정 > 개인정보 보호 > 정책 가이드"에 제안 문구만 등록합니다.
 *   사이트의 개인정보 처리방침 페이지를 자동으로 만들거나 수정하지 않습니다.
 * - 문구는 현재 소스가 실제로 처리하는 정보만 설명합니다 (submission.php, security.php, turnstile.php).
 * - 방명록 글은 이메일·회원 계정과 연결되지 않아 본인 확인 기반 자동 매칭이 불가능하므로,
 *   개인정보 내보내기(exporter)·삭제(eraser)는 등록하지 않습니다. 이름만으로 매칭하지 않습니다.
 * - Turnstile 설정에 따라 문구를 바꾸지 않습니다 (정책 가이드의 "변경됨" 알림 반복 방지). 해당 절은 조건부로 안내합니다.
 *
 * @package ZZALGUN_Guestbook
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 개인정보 처리방침 가이드에 ZZALGUN Guestbook 제안 문구를 등록합니다 (admin_init).
 *
 * @return void
 */
function zzalgun_gbook_privacy_policy_content() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}

	$tip = static function ( $text ) {
		return '<p class="privacy-policy-tutorial">' . esc_html( $text ) . '</p>';
	};
	$p   = static function ( $text ) {
		return '<p>' . esc_html( $text ) . '</p>';
	};
	$h   = static function ( $text ) {
		return '<h3>' . esc_html( $text ) . '</h3>';
	};

	$content  = $tip( __( 'ZZALGUN Guestbook stores only the information described below. Review this text, adapt it to how your site is run and add the parts that apply to your privacy policy. Whether your site meets the privacy laws that apply to it depends on your own setup. This text alone does not make your site compliant.', 'zzalgun-guestbook' ) );
	$content .= '<strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'zzalgun-guestbook' ) . ' </strong>';

	$content .= $h( __( 'Guestbook', 'zzalgun-guestbook' ) );
	$content .= $p( __( 'When you leave a message in our guestbook, we store the name and message you enter, the date and time it was posted, and whether it is shown publicly. Depending on our settings, new messages are published right away or after an administrator reviews them. Once published, anyone who visits the guestbook page can see your name and message. Please do not enter personal or sensitive information.', 'zzalgun-guestbook' ) );
	$content .= $p( __( 'The guestbook does not ask for an email address, is not linked to user accounts and does not set cookies. Your IP address is not saved with your message.', 'zzalgun-guestbook' ) );
	$content .= $p( __( 'Messages are kept until a site administrator deletes them. Administrators can also make a message private so that it is no longer shown publicly. Site administrators can see all messages, including private ones.', 'zzalgun-guestbook' ) );

	$content .= $h( __( 'Spam protection', 'zzalgun-guestbook' ) );
	$content .= $p( __( 'To prevent spam, our site uses an identifier calculated from your IP address (for IPv6 addresses, from the network part) with a keyed hash function. It is stored as temporary data in our site\'s database, or in its object cache if one is used. The record that limits how often messages can be posted has an expiration time of 60 seconds, and the record that limits the number of messages per hour expires one hour after the first message it counts.', 'zzalgun-guestbook' ) );
	$content .= $p( __( 'After a record expires, it is no longer used. An expired record may remain stored in the database until WordPress removes it, for example when the record is read again or during WordPress\'s cleanup of expired temporary data. If an object cache is used, when expired data is actually removed depends on that cache.', 'zzalgun-guestbook' ) );
	$content .= $p( __( 'This identifier is not your IP address itself, but it is not anonymous: with the site\'s secret keys, it can be linked to an IP address that is already known.', 'zzalgun-guestbook' ) );
	$content .= $p( __( 'The form also contains a signed value with the time the form was displayed. It is used to detect automated submissions, is sent together with your message and is not stored.', 'zzalgun-guestbook' ) );

	$content .= $h( __( 'Cloudflare Turnstile', 'zzalgun-guestbook' ) );
	$content .= $tip( __( 'Include this part only if Cloudflare Turnstile is turned on in the guestbook settings. When Turnstile is off, the guestbook does not connect to Cloudflare.', 'zzalgun-guestbook' ) );
	// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Privacy policy text naming the Turnstile host, not a loaded resource.
	$content .= $p( __( 'Our guestbook form uses Cloudflare Turnstile to block automated spam. When you open the guestbook page, your browser loads a script from Cloudflare (challenges.cloudflare.com), and Cloudflare may receive your IP address, information about your browser and device, and data from the security check. When you submit a message, our site sends the result token of this check to Cloudflare to verify it. Your name and message are not sent to Cloudflare.', 'zzalgun-guestbook' ) );
	$content .= '<p><a href="' . esc_url( ZZALGUN_GBOOK_TURNSTILE_PRIVACY_URL ) . '">' . esc_html__( 'Cloudflare Privacy Policy', 'zzalgun-guestbook' ) . '</a> · <a href="' . esc_url( ZZALGUN_GBOOK_TURNSTILE_TERMS_URL ) . '">' . esc_html__( 'Cloudflare Website Terms of Use', 'zzalgun-guestbook' ) . '</a></p>';

	$content .= $h( __( 'Your requests', 'zzalgun-guestbook' ) );
	$content .= $p( __( 'Because the guestbook does not collect email addresses or link messages to accounts, we cannot find your messages automatically. If you would like a message removed, contact us with the name you used, the approximate date and part of the message. We may ask you to confirm that the message is yours before we delete it.', 'zzalgun-guestbook' ) );

	$content .= $tip( __( 'ZZALGUN Guestbook does not add a personal data exporter or eraser to the WordPress privacy tools, because messages cannot be reliably matched to an email address. Do not match messages by name alone. After verifying the identity of the person making the request, find the messages in ZZALGUN > Guestbook > Entries and make them private or delete them permanently.', 'zzalgun-guestbook' ) );
	$content .= $tip( __( 'When the plugin is deleted, what happens to guestbook messages depends on Settings > Data management: new installations delete all guestbook data by default, and sites updated from version 1.0.1 or earlier keep the messages unless deleting them was chosen. Deleting the plugin also removes the spam protection records stored in the database; records kept in an external object cache cannot be listed, so they are left for that cache to remove. If your site uses page caching, hidden or deleted messages may stay visible in cached pages until the cache is cleared. Your web server and hosting provider may keep their own access logs, which this plugin does not control.', 'zzalgun-guestbook' ) );

	wp_add_privacy_policy_content( 'ZZALGUN Guestbook', wp_kses_post( $content ) );
}
