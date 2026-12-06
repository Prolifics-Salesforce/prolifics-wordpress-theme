<?php
/**
 * Lead forms: POST /api/lead. The visitor's details go browser -> this site -> HubSpot Forms API (authenticated).
 * No HubSpot script runs in the browser, so an ad blocker cannot drop a lead, and only the fields listed in
 * $allowed (plus the checked journey properties) ever leave this function.
 *
 * Requests: JSON { fields, context: { pageUri, pageName, hutk }, journey, first_touch } from the page script,
 * answered with JSON; or a plain form post (visitor without JavaScript), answered with a redirect to /thank-you.
 *
 * Nothing a visitor typed is stored in WordPress or written to a log: errors record the HubSpot status only.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function pl_lead_clean( $v, $max = 500 ) {
	if ( ! is_scalar( $v ) ) {
		return '';
	}
	$v = trim( wp_check_invalid_utf8( (string) $v ) );
	return function_exists( 'mb_substr' ) ? mb_substr( $v, 0, $max ) : substr( $v, 0, $max );
}

function pl_lead_line( $v, $max ) {
	return preg_replace( '/\s+/', ' ', preg_replace( '/\s*\|\s*/', ' - ', pl_lead_clean( $v, $max ) ) );
}

/* Form guard: a one-time token plus a short calculation in the browser (assets/theme/guard.js). */

function pl_guard_bits() {
	return (int) apply_filters( 'prolifics_guard_bits', 15 );
}

function pl_guard_sign( $ts, $rand ) {
	return substr( hash_hmac( 'sha256', $ts . '.' . $rand, wp_salt( 'nonce' ) ), 0, 24 );
}

/** GET /pl-api/token */
function pl_guard_issue() {
	$ts   = time();
	$rand = bin2hex( random_bytes( 8 ) );
	pl_send_json( 200, array( 'c' => $ts . '.' . $rand . '.' . pl_guard_sign( $ts, $rand ), 'd' => pl_guard_bits() ) );
}

/** True when the token is ours, recent, solved and not used before. */
function pl_guard_ok( $token ) {
	if ( ! is_string( $token ) || ! preg_match( '/^(\d{9,11})\.([0-9a-f]{16})\.([0-9a-f]{24}):(\d{1,12})$/', $token, $m ) ) {
		return false;
	}
	$age = time() - (int) $m[1];
	if ( $age < 0 || $age > 3 * HOUR_IN_SECONDS || ! hash_equals( pl_guard_sign( $m[1], $m[2] ), $m[3] ) ) {
		return false;
	}
	$bits = pl_guard_bits();
	$head = hexdec( substr( hash( 'sha256', $m[1] . '.' . $m[2] . '.' . $m[3] . ':' . $m[4] ), 0, 8 ) );
	if ( ( $head >> ( 32 - $bits ) ) !== 0 ) {
		return false;
	}
	$key = 'pl_tk_' . md5( $m[2] . $m[3] );
	if ( get_transient( $key ) ) {
		return false;
	}
	set_transient( $key, 1, 3 * HOUR_IN_SECONDS );
	return true;
}

function pl_lead_ip() {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	/** Behind a proxy or CDN, return the visitor's address from the header that proxy sets. */
	$ip = (string) apply_filters( 'prolifics_lead_ip', $ip );
	return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
}

/** At most 5 submissions in 10 minutes from one address. */
function pl_lead_limited( $ip ) {
	$key  = 'pl_lead_' . md5( $ip ? $ip : 'unknown' );
	$now  = time();
	$hits = array_filter( (array) get_transient( $key ), function ( $t ) use ( $now ) { return $now - (int) $t < 600; } );
	if ( count( $hits ) >= 5 ) {
		return true;
	}
	$hits[] = $now;
	set_transient( $key, array_values( $hits ), 600 );
	return false;
}

/** Contact properties for the journey before the form, or an empty list when there is nothing valid to send. */
function pl_lead_journey( $raw_list, $raw_first ) {
	$out   = array();
	$path  = '~^/[A-Za-z0-9\-._\~/%]*$~';
	$now   = ( time() + DAY_IN_SECONDS ) * 1000;
	$list  = array();
	foreach ( array_slice( is_array( $raw_list ) ? array_values( $raw_list ) : array(), -30 ) as $e ) {
		$ts = is_array( $e ) && isset( $e['ts'] ) && is_numeric( $e['ts'] ) ? (float) $e['ts'] : 0;
		if ( is_array( $e ) && isset( $e['path'] ) && is_string( $e['path'] ) && strlen( $e['path'] ) <= 200 && preg_match( $path, $e['path'] ) && $ts > 1.6e12 && $ts < $now ) {
			$list[] = array( 'path' => $e['path'], 'title' => pl_lead_line( isset( $e['title'] ) ? $e['title'] : '', 120 ), 'ts' => $ts );
		}
	}
	if ( $list ) {
		$lines = array();
		$last  = '';
		foreach ( $list as $e ) {
			$lines[] = gmdate( 'Y-m-d H:i', (int) ( $e['ts'] / 1000 ) ) . ' UTC | ' . ( $e['title'] ? $e['title'] : '(no title)' ) . ' | ' . $e['path'];
			if ( preg_match( '~^/(resources|events)/.~', $e['path'] ) ) {
				$last = $e['path'];
			}
		}
		$out['pre_submission_journey']   = implode( "\n", $lines );
		$out['pages_viewed_before_form'] = (string) count( $list );
		if ( $last ) {
			$out['last_resource_viewed'] = $last;
		}
	}
	$f       = is_array( $raw_first ) ? $raw_first : array();
	$landing = isset( $f['landing'] ) && is_string( $f['landing'] ) && strlen( $f['landing'] ) <= 200 && preg_match( $path, $f['landing'] ) ? $f['landing'] : ( $list ? $list[0]['path'] : '' );
	if ( $landing ) {
		$out['first_page_seen'] = $landing;
	}
	$ref = pl_lead_line( isset( $f['referrer'] ) ? $f['referrer'] : '', 300 );
	if ( preg_match( '~^https?://[^\s?#]+$~i', $ref ) ) {
		$out['first_referrer'] = $ref;
	}
	foreach ( array( 'utm_source', 'utm_medium', 'utm_campaign' ) as $k ) {
		$x = pl_lead_line( isset( $f[ $k ] ) ? $f[ $k ] : '', 120 );
		if ( '' !== $x ) {
			$out[ 'first_' . $k ] = $x;
		}
	}
	return $out;
}

function pl_lead_post( $url, $token, $payload ) {
	$r = wp_remote_post(
		$url,
		array(
			'timeout' => 15,
			'headers' => array( 'Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token ),
			'body'    => wp_json_encode( $payload ),
		)
	);
	if ( is_wp_error( $r ) ) {
		return array( 'ok' => false, 'status' => 0, 'types' => array() );
	}
	$status = (int) wp_remote_retrieve_response_code( $r );
	$ok     = $status >= 200 && $status < 300;
	$types  = array();
	if ( ! $ok ) {
		$j = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		foreach ( (array) ( isset( $j['errors'] ) ? $j['errors'] : array() ) as $e ) {
			if ( isset( $e['errorType'] ) ) {
				$types[] = (string) $e['errorType'];
			}
		}
	}
	return array( 'ok' => $ok, 'status' => $status, 'types' => $types );
}

function pl_lead_handle() {
	$ctype   = isset( $_SERVER['CONTENT_TYPE'] ) ? (string) $_SERVER['CONTENT_TYPE'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$is_form = (bool) preg_match( '~application/x-www-form-urlencoded|multipart/form-data~i', $ctype );
	$reply   = function ( $code, $obj ) use ( $is_form ) {
		if ( $is_form ) {   // no JavaScript in the browser: answer with a page, not JSON
			nocache_headers();
			wp_safe_redirect( home_url( 200 === $code ? '/thank-you' : '/contact' ), 303 );
			exit;
		}
		pl_send_json( $code, $obj );
	};
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ( 'POST' !== $method ) {
		header( 'Allow: POST' );
		$reply( 405, array( 'ok' => false, 'error' => 'Method not allowed' ) );
	}
	// Only this site's own pages may post here.
	$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? rtrim( (string) $_SERVER['HTTP_ORIGIN'], '/' ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ( $origin ) {
		$mine  = wp_parse_url( home_url() );
		$hosts = array( $mine['host'] . ( isset( $mine['port'] ) ? ':' . $mine['port'] : '' ) );
		foreach ( array( 'HTTP_HOST', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_ORIGINAL_HOST' ) as $h ) {
			if ( ! empty( $_SERVER[ $h ] ) ) {
				$hosts[] = trim( explode( ',', (string) $_SERVER[ $h ] )[0] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			}
		}
		$from = strtolower( (string) preg_replace( '~^https?://~i', '', $origin ) );
		if ( ! in_array( $from, array_map( 'strtolower', $hosts ), true ) && ! apply_filters( 'prolifics_lead_origin_allowed', false, $origin ) ) {
			$reply( 403, array( 'ok' => false, 'error' => 'Origin not allowed' ) );
		}
	}

	$ctx   = array();
	$extra = array();
	// phpcs:disable WordPress.Security.NonceVerification -- public form; origin check, honeypot and rate limit apply instead
	if ( $is_form ) {
		$input = wp_unslash( $_POST );
	} else {
		$body  = json_decode( (string) file_get_contents( 'php://input' ), true );
		$input = is_array( $body ) && isset( $body['fields'] ) ? $body['fields'] : null;
		$ctx   = is_array( $body ) && isset( $body['context'] ) && is_array( $body['context'] ) ? $body['context'] : array();
		if ( is_array( $body ) && pl_opt( 'hs_journey' ) ) {
			$extra = pl_lead_journey( isset( $body['journey'] ) ? $body['journey'] : null, isset( $body['first_touch'] ) ? $body['first_touch'] : null );
		}
	}
	// phpcs:enable
	if ( ! is_array( $input ) || ( $input && array_keys( $input ) === range( 0, count( $input ) - 1 ) ) ) {
		$reply( 400, array( 'ok' => false, 'error' => 'Expected form fields' ) );
	}

	// Honeypot: bots fill the hidden field. Answer as if it worked, send nothing.
	if ( ! empty( $input['website_url'] ) ) {
		$reply( 200, array( 'ok' => true ) );
	}
	$dry = defined( 'PROLIFICS_HUBSPOT_DRY_RUN' ) && PROLIFICS_HUBSPOT_DRY_RUN;
	$ip  = pl_lead_ip();
	if ( pl_opt( 'lead_guard' ) && apply_filters( 'prolifics_lead_guard', true ) ) {
		$token = isset( $_SERVER['HTTP_X_PL_TOKEN'] ) ? (string) $_SERVER['HTTP_X_PL_TOKEN'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! pl_guard_ok( $token ) ) {
			$reply( 403, array( 'ok' => false, 'error' => 'We could not confirm this came from the form. Please reload the page and try again.' ) );
		}
	}
	if ( ! $dry && pl_lead_limited( $ip ) ) {
		$reply( 429, array( 'ok' => false, 'error' => 'Too many requests. Please try again in a few minutes.' ) );
	}

	$allowed = array( 'firstname', 'lastname', 'email', 'phone', 'company', 'jobtitle', 'country', 'message' );   // default HubSpot contact properties
	$v       = array();
	foreach ( $allowed as $n ) {
		$x = pl_lead_clean( isset( $input[ $n ] ) ? $input[ $n ] : '', 'message' === $n ? 5000 : 500 );
		if ( '' !== $x ) {
			$v[ $n ] = $x;
		}
	}
	if ( empty( $v['firstname'] ) || empty( $v['lastname'] ) ) {
		$reply( 400, array( 'ok' => false, 'error' => 'First and last name are required' ) );
	}
	if ( empty( $v['email'] ) || ! preg_match( '/^[^@\s]+@[^@\s]+\.[^@\s]{2,}$/', $v['email'] ) ) {
		$reply( 400, array( 'ok' => false, 'error' => 'A valid email is required' ) );
	}

	$interest = pl_lead_clean( isset( $input['interest'] ) ? $input['interest'] : '', 80 );
	$prop     = preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) pl_opt( 'hs_interest' ) ) );
	$fields   = function ( $as_property, $with_journey ) use ( $v, $extra, $interest, $prop ) {
		$f = $with_journey ? array_merge( $v, $extra ) : $v;
		if ( '' !== $interest && $as_property ) {
			$f[ $prop ] = $interest;
		} elseif ( '' !== $interest ) {
			$f['message'] = substr( 'Area of interest: ' . $interest . ( isset( $v['message'] ) ? "\n\n" . $v['message'] : '' ), 0, 5000 );
		}
		$out = array();
		foreach ( $f as $name => $value ) {
			$out[] = array( 'objectTypeId' => '0-1', 'name' => $name, 'value' => $value );
		}
		return $out;
	};

	$referer  = isset( $_SERVER['HTTP_REFERER'] ) ? (string) $_SERVER['HTTP_REFERER'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$page_uri = esc_url_raw( pl_lead_clean( ! empty( $ctx['pageUri'] ) ? $ctx['pageUri'] : $referer, 2000 ) );
	$context  = array_filter(
		array(
			'hutk'      => isset( $ctx['hutk'] ) && is_string( $ctx['hutk'] ) && preg_match( '/^[0-9a-f]{32}$/i', $ctx['hutk'] ) ? $ctx['hutk'] : '',
			'pageUri'   => $page_uri,
			'pageName'  => pl_lead_clean( isset( $ctx['pageName'] ) ? $ctx['pageName'] : '', 300 ),
			'ipAddress' => $ip,
		)
	);
	$payload = array( 'submittedAt' => (int) round( microtime( true ) * 1000 ), 'fields' => $fields( '' !== $prop, true ), 'context' => (object) $context );
	$sub     = (int) pl_opt( 'hs_subscription' );
	$opt_in  = isset( $input['marketing_opt_in'] ) && in_array( (string) $input['marketing_opt_in'], array( 'true', 'on', '1' ), true );
	$consent = array(
		'consentToProcess' => true,
		'text'             => 'I agree that Prolifics may use these details to respond to my request.',
		'communications'   => $sub && $opt_in ? array( array( 'value' => true, 'subscriptionTypeId' => $sub, 'text' => 'Send me Prolifics insights and event invitations.' ) ) : array(),
	);
	if ( $sub && $opt_in ) {
		$payload['legalConsentOptions'] = array( 'consent' => $consent );
	}
	if ( $dry ) {
		$reply( 200, array( 'ok' => true, 'dryRun' => true, 'payload' => $payload ) );
	}

	$token   = pl_opt( 'hs_token' );
	$portal  = preg_replace( '/\D/', '', (string) pl_opt( 'hs_portal_id' ) );
	$form_id = trim( (string) pl_opt( 'hs_form_id' ) );
	$event   = sanitize_title( pl_lead_clean( isset( $input['happening'] ) ? $input['happening'] : '', 120 ) );
	if ( $event ) {
		// An event registration goes to that event's own HubSpot form. The ID is looked up here, never taken from the browser.
		$row = pl_event_find( $event );
		if ( ! $row || ! pl_is_guid( $row['formId'] ) || 'past' === strtolower( $row['status'] ) ) {
			$reply( 400, array( 'ok' => false, 'error' => 'Registration is not open for this event' ) );
		}
		$form_id = $row['formId'];
	}
	if ( ! $token || ! $portal || ! pl_is_guid( $form_id ) ) {
		error_log( 'Prolifics lead form is not configured: set the HubSpot token, Hub ID and form ID under Settings > HubSpot.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		$reply( 500, array( 'ok' => false, 'error' => 'The form is not configured' ) );
	}

	$url = pl_hs_base( true ) . '/submissions/v3/integration/secure/submit/' . $portal . '/' . $form_id;
	$r   = pl_lead_post( $url, $token, $payload );
	$has = function ( $types, $prefix ) {
		foreach ( $types as $t ) {
			if ( 0 === strpos( $t, $prefix ) ) {
				return true;
			}
		}
		return false;
	};
	if ( ! $r['ok'] && $has( $r['types'], 'MISSING_PROCESSING_CONSENT' ) && empty( $payload['legalConsentOptions'] ) ) {
		// The HubSpot form has consent options turned on. The visitor accepted the notice under the button: say so.
		$payload['legalConsentOptions'] = array( 'consent' => $consent );
		$r                              = pl_lead_post( $url, $token, $payload );
	}
	$with_journey = ! empty( $extra );
	if ( ! $r['ok'] && $with_journey && 400 === $r['status'] ) {
		// HubSpot refused the journey properties (most likely one does not exist in this portal yet): keep the lead.
		$with_journey      = false;
		$payload['fields'] = $fields( '' !== $prop, false );
		$r                 = pl_lead_post( $url, $token, $payload );
	}
	if ( ! $r['ok'] && '' !== $interest && '' !== $prop && 400 === $r['status'] ) {
		// HubSpot refused the area of interest as a property (unknown property or value): put it in the message.
		$payload['fields'] = $fields( false, $with_journey );
		$r                 = pl_lead_post( $url, $token, $payload );
	}
	if ( $r['ok'] ) {
		$reply( 200, array( 'ok' => true ) );
	}
	error_log( 'Prolifics lead form: HubSpot did not accept a submission (status ' . $r['status'] . ( $r['types'] ? ', ' . implode( ', ', $r['types'] ) : '' ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	if ( 0 === $r['status'] ) {
		$reply( 502, array( 'ok' => false, 'error' => 'Could not reach HubSpot' ) );
	}
	$reply( 429 === $r['status'] ? 503 : 502, array( 'ok' => false, 'error' => 'HubSpot did not accept the submission' ) );
}
