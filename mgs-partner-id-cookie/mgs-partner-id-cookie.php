<?php
/**
 * Plugin Name:	Money Guy Partner ID Cookie
 * Description: Sets a cookie from the partner_id query parameter for affiliate tracking and compliance displays
 * Version:			1.4
 * Author:			Andre Fredette
 * Author URI:	https://andre.dev
 */

add_action( 'init', 'mgs_set_partner_id_cookie', 1 );
add_action( 'wp_head', 'mgs_partner_id_cookie_js_fallback', 1 );

/**
 * Validate a partner ID: letters, digits, "_" and "-" only, 1-64 characters, after trimming.
 * Anything else is rejected (never cleaned or truncated).
 *
 * @param mixed $raw Raw value.
 * @return string The valid ID, or '' if invalid.
 */
function mgs_partner_id_normalize( $raw ) {
	if ( ! is_string( $raw ) ) {
		return '';
	}

	$value = trim( wp_unslash( $raw ) );

	// \z (not $) so a trailing newline cannot slip through.
	return preg_match( '/^[A-Za-z0-9_-]{1,64}\z/', $value ) ? $value : '';
}

/**
 * Get the partner_id from the raw query string, the same way the JS fallback does.
 *
 * Reads $_SERVER['QUERY_STRING'] instead of $_GET, because PHP rewrites dots and
 * spaces in parameter names to underscores ("partner.id", "partner id").
 * Only the exact key "partner_id" counts; arrays like "partner_id[]" are ignored.
 * If the key appears more than once, the last occurrence wins (as in $_GET).
 *
 * @return string|null Raw value of the last exact partner_id parameter, or null if absent.
 */
function mgs_partner_id_from_query_string() {
	if ( empty( $_SERVER['QUERY_STRING'] ) || ! is_string( $_SERVER['QUERY_STRING'] ) ) {
		return null;
	}

	$value = null;

	foreach ( explode( '&', wp_unslash( $_SERVER['QUERY_STRING'] ) ) as $pair ) {
		$parts = explode( '=', $pair, 2 );

		// urldecode() on the key matches how PHP and URLSearchParams decode names.
		if ( 'partner_id' !== urldecode( $parts[0] ) ) {
			continue;
		}

		$value = isset( $parts[1] ) ? urldecode( $parts[1] ) : '';
	}

	return $value;
}

/**
 * Read the stored mgs_partner_id cookie, only if it is a valid partner ID.
 *
 * @return string The valid stored ID, or '' if missing or invalid.
 */
function mgs_partner_id_read_cookie() {
	if ( ! isset( $_COOKIE['mgs_partner_id'] ) ) {
		return '';
	}

	return mgs_partner_id_normalize( $_COOKIE['mgs_partner_id'] );
}

/**
 * Server-side cookie set (runs when the request actually hits PHP).
 */
function mgs_set_partner_id_cookie() {
	if ( headers_sent() ) {
		return;
	}

	$raw = mgs_partner_id_from_query_string();
	if ( null === $raw ) {
		return;
	}

	// The decoded query value is not magic-quoted, unlike $_COOKIE; add slashes so
	// the wp_unslash() inside normalize() does not strip real backslashes (e.g. "a\b").
	$partner_id = mgs_partner_id_normalize( addslashes( $raw ) );

	// Invalid or already stored: leave the existing cookie alone.
	if ( '' === $partner_id || mgs_partner_id_read_cookie() === $partner_id ) {
		return;
	}

	setcookie(
		'mgs_partner_id',
		$partner_id,
		array(
			'expires'  => time() + YEAR_IN_SECONDS,
			'path'     => '/',
			'secure'   => true,
			'httponly' => false, // Readable by JavaScript.
			'samesite' => 'Lax',
		)
	);

	// Make the validated value available to the rest of the current request.
	$_COOKIE['mgs_partner_id'] = $partner_id;
}

/**
 * Client-side fallback. Always present in the HTML so it works on cached pages.
 * Contains no request data; it reads the URL and cookie in the browser.
 * Mirrors the PHP validation so both paths store the same value.
 */
function mgs_partner_id_cookie_js_fallback() {
	if ( is_admin() ) {
		return;
	}
	?>
	<script data-cfasync="false">
	(function () {
		'use strict';

		/** Same rule as mgs_partner_id_normalize(): trim, then [A-Za-z0-9_-]{1,64}. */
		function normalize(raw) {
			if (typeof raw !== 'string') return '';
			// Same characters PHP trim() strips: space, tab, LF, CR, NUL, VT.
			var v = raw.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '');
			return /^[A-Za-z0-9_-]{1,64}$/.test(v) ? v : '';
		}

		/** Stored cookie if valid, otherwise ''. Invalid legacy values are never trusted. */
		function readCookie() {
			var m = document.cookie.match(/(?:^|;\s*)mgs_partner_id=([^;]*)/);
			if (!m) return '';
			var v;
			try { v = decodeURIComponent(m[1]); } catch (e) { v = m[1]; }
			return normalize(v);
		}

		try {
			// Exact key only; the last occurrence wins, matching PHP.
			var all = new URLSearchParams(location.search).getAll('partner_id');
			if (!all.length) return;
			var value = normalize(all.pop());
			if (!value || readCookie() === value) return;
			// A valid ID needs no encoding; encodeURIComponent keeps it safe regardless.
			document.cookie = 'mgs_partner_id=' + encodeURIComponent(value) +
				'; path=/; max-age=31536000; Secure; SameSite=Lax';
		} catch (e) {}
	})();
	</script>
	<?php
}
