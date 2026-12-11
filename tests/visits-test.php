<?php
/**
 * Tests of the visitor reference, finding visits and dashboard links (class Visits and its
 * filters). Run in the dev container:
 *
 *   docker compose -f .devcontainer/docker-compose.yml exec -T wordpress wp eval-file /workspace/tests/visits-test.php
 *
 * Uses a separate table prefix in the WordPress database and restores all settings afterwards,
 * so the dev site's demo data is left alone.
 *
 * @package NemvoAnalytics
 */

use NemvoAnalytics\Admin;
use NemvoAnalytics\Bot;
use NemvoAnalytics\Collector;
use NemvoAnalytics\DB;
use NemvoAnalytics\Privacy;
use NemvoAnalytics\Settings;
use NemvoAnalytics\Visits;

defined( 'ABSPATH' ) || exit;

$GLOBALS['nva_fail'] = 0;
$GLOBALS['nva_pass'] = 0;

function nva_ok( $cond, $msg ) {
	if ( $cond ) {
		$GLOBALS['nva_pass']++;
		WP_CLI::log( "ok   $msg" );
	} else {
		$GLOBALS['nva_fail']++;
		WP_CLI::log( "FAIL $msg" );
	}
}

/** Make the next calls look like a request from this browser. */
function nva_as( $ip, $ua, array $headers = array() ) {
	unset( $_SERVER['HTTP_DNT'], $_SERVER['HTTP_SEC_GPC'] );
	$_SERVER['REMOTE_ADDR']     = $ip;
	$_SERVER['HTTP_USER_AGENT'] = $ua;
	foreach ( $headers as $name => $value ) {
		$_SERVER[ $name ] = $value;
	}
}

/** Send a page view to the collector like a browser would; returns its session row. */
function nva_visit( $ip, $ua ) {
	nva_as( $ip, $ua );
	$pv      = bin2hex( random_bytes( 8 ) );
	$request = new WP_REST_Request( 'POST', '/' . Collector::NS . '/e' );
	$request->set_body(
		wp_json_encode(
			array(
				't'  => 'pv',
				'id' => $pv,
				'u'  => home_url( '/services/cloud-migration/' ),
				'r'  => '',
				'ti' => 'Cloud migration',
				'w'  => 1920,
				'tz' => 'Europe/Stockholm',
				'l'  => 'sv-SE',
				'tp' => 0,
				'b'  => 0,
				'c'  => array(
					'type' => 'page',
					'id'   => 0,
				),
			)
		)
	);
	$request->set_header( 'accept-language', 'sv-SE,sv;q=0.9' );
	$request->set_header( 'sec-fetch-site', 'same-origin' );
	rest_do_request( $request );
	Collector::flush();
	$db = DB::conn();
	return $db->get_row( $db->prepare( 'SELECT s.* FROM `' . DB::table( 'sessions' ) . '` s JOIN `' . DB::table( 'pageviews' ) . '` p ON p.session_id = s.id WHERE p.pv = %s', $pv ), ARRAY_A ); // phpcs:ignore
}

function nva_set( array $changes ) {
	update_option( Settings::OPTION, array_merge( Settings::get(), $changes ) );
	Settings::flush();
}

// Isolate: test tables with their own prefix, settings restored at the end.
global $wpdb;
$saved        = array(
	'settings' => get_option( Settings::OPTION ),
	'storage'  => get_option( DB::STORAGE_OPTION ),
	'prefix'   => $wpdb->prefix,
	'server'   => $_SERVER,
	'user'     => get_current_user_id(),
);
$wpdb->prefix = 'nvatest_';
DB::install( 'local' );
DB::truncate( 'local' );
update_option( DB::STORAGE_OPTION, 'local' );
$reset_static = new ReflectionProperty( DB::class, 'active' );
$reset_static->setAccessible( true );
$reset_static->setValue( null, null );
nva_set(
	array(
		'tracking_enabled' => 1,
		'exclude_roles'    => array( 'administrator' ),
		'exclude_ips'      => '',
		'respect_dnt'      => 1,
	)
);
wp_set_current_user( 0 );

$ip = '81.236.10.20';
$ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';

WP_CLI::log( '== The current visitor' );
nva_as( $ip, $ua );
$ref = apply_filters( 'nemvo_analytics_current_visitor', '' );
nva_ok( preg_match( '/^[a-f0-9]{16}$/', $ref ) && Privacy::visitor_hash( $ip, $ua ) === $ref, "a tracked request has a reference ($ref), the same hash visits are stored with" );
nva_as( $ip, $ua . ' Edg/141.0' );
nva_ok( apply_filters( 'nemvo_analytics_current_visitor', '' ) !== $ref, 'another browser on the same address has another reference' );
nva_as( $ip, $ua, array( 'HTTP_DNT' => '1' ) );
nva_ok( '' === apply_filters( 'nemvo_analytics_current_visitor', '' ), 'none with Do Not Track when it is respected' );
nva_as( $ip, $ua, array( 'HTTP_SEC_GPC' => '1' ) );
nva_ok( '' === apply_filters( 'nemvo_analytics_current_visitor', '' ), 'none with Global Privacy Control' );
nva_set( array( 'respect_dnt' => 0 ) );
nva_ok( $ref === apply_filters( 'nemvo_analytics_current_visitor', '' ), 'a reference with the signal when it is not respected' );
nva_set( array( 'respect_dnt' => 1 ) );
nva_as( $ip, $ua );
nva_set( array( 'exclude_ips' => "10.0.0.0/8\n81.236.10.0/24" ) );
nva_ok( '' === apply_filters( 'nemvo_analytics_current_visitor', '' ), 'none from an excluded address range' );
nva_set( array( 'exclude_ips' => '' ) );
nva_set( array( 'tracking_enabled' => 0 ) );
nva_ok( '' === apply_filters( 'nemvo_analytics_current_visitor', '' ), 'none when tracking is off' );
nva_set( array( 'tracking_enabled' => 1 ) );
$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) $admins[0] );
nva_ok( '' === apply_filters( 'nemvo_analytics_current_visitor', '' ), 'none for a logged-in role that is not tracked' );
wp_set_current_user( 0 );
nva_ok( $ref === apply_filters( 'nemvo_analytics_current_visitor', 'kept' ), 'the filter answers with its own reference when it has one' );
nva_set( array( 'tracking_enabled' => 0 ) );
nva_ok( 'kept' === apply_filters( 'nemvo_analytics_current_visitor', 'kept' ), 'and leaves an earlier value alone when it has none' );
nva_set( array( 'tracking_enabled' => 1 ) );

WP_CLI::log( '== Finding visits' );
$s1    = nva_visit( $ip, $ua );
$other = $ua . ' Edg/141.0';
$s2    = nva_visit( '81.236.10.21', $other );
$ref2  = Privacy::visitor_hash( '81.236.10.21', $other );
$now   = time();
nva_ok( $s1 && $s2 && $s1['visitor'] === $ref && $s2['visitor'] === $ref2 && $s1['id'] !== $s2['id'], 'two visits stored under their references' );
$found = apply_filters(
	'nemvo_analytics_find_visits',
	array(),
	array(
		'a'  => array(
			'visitor' => $ref,
			'time'    => $now,
		),
		7    => array(
			'visitor' => strtoupper( $ref2 ),
			'time'    => (string) $now,
		),
		'b'  => array(
			'visitor' => $ref,
			'time'    => $now - 2 * DAY_IN_SECONDS,
		),
		'c'  => array(
			'visitor' => $ref,
			'time'    => $now + 2 * HOUR_IN_SECONDS,
		),
		'd'  => array(
			'visitor' => 'not-a-reference',
			'time'    => $now,
		),
		'e'  => array( 'visitor' => $ref ),
		'f'  => 'nonsense',
		'ff' => array(
			'visitor' => 'ffffffffffffffff',
			'time'    => $now,
		),
	)
);
nva_ok( array( 'a', 7 ) === array_keys( $found ), 'found for the right keys only: ' . wp_json_encode( array_keys( $found ) ) );
$a = $found['a'] ?? array();
nva_ok( (int) $s1['id'] === ( $a['id'] ?? 0 ) && (int) $s2['id'] === ( $found[7]['id'] ?? 0 ), 'each reference finds its own visit (upper case and a numeric string time are fine)' );
nva_ok( 1 === ( $a['pages'] ?? 0 ) && $s1['started_at'] === ( $a['started'] ?? '' ) && false === ( $a['automated'] ?? null ) && (int) $s1['bot_score'] === ( $a['score'] ?? -1 ), 'with pages, start, score and automated: ' . wp_json_encode( array_intersect_key( $a, array_flip( array( 'pages', 'started', 'score', 'automated' ) ) ) ) );
nva_ok( count( array_intersect( array( 'country', 'region', 'city', 'company', 'network', 'org' ), array_keys( $a ) ) ) === 6, 'and location and organisation fields' );
$day = substr( $s1['started_at'], 0, 10 );
nva_ok( admin_url( 'admin.php?page=' . Admin::SLUG ) . '#from=' . $day . '&to=' . $day . '&traffic=all&visit=' . $s1['id'] === ( $a['url'] ?? '' ), 'with a link that opens the visit on its day: ' . ( $a['url'] ?? '' ) );
$slack = Visits::find(
	array(
		'before' => array(
			'visitor' => $ref,
			'time'    => $now - 100,
		),
		'early'  => array(
			'visitor' => $ref,
			'time'    => $now - 600,
		),
	)
);
nva_ok( isset( $slack['before'] ) && ! isset( $slack['early'] ), 'a visit stored up to two minutes after the reference was taken still matches, ten minutes does not' );
nva_ok( array() === Visits::find( array() ) && array() === apply_filters( 'nemvo_analytics_find_visits', array(), 'nonsense' ), 'nothing asked, nothing found' );
nva_ok( array( 'x' => 1 ) + $found === apply_filters( 'nemvo_analytics_find_visits', array( 'x' => 1 ), array( 'a' => array( 'visitor' => $ref, 'time' => $now ), 7 => array( 'visitor' => $ref2, 'time' => $now ) ) ), 'an earlier filter result is kept' );

// The newest visit wins when the visitor came back after the session timeout.
$db      = DB::conn();
$timeout = (int) Settings::get( 'session_timeout' ) * MINUTE_IN_SECONDS;
$db->update( DB::table( 'sessions' ), array( 'started_at' => wp_date( 'Y-m-d H:i:s', $now - 3 * $timeout ), 'last_seen' => wp_date( 'Y-m-d H:i:s', $now - 2 * $timeout ) ), array( 'id' => $s1['id'] ) );
$s3   = nva_visit( $ip, $ua );
$both = Visits::find(
	array(
		'then' => array(
			'visitor' => $ref,
			'time'    => $now - 2 * $timeout - 60,
		),
		'now'  => array(
			'visitor' => $ref,
			'time'    => $now,
		),
		'gap'  => array(
			'visitor' => $ref,
			'time'    => $now - intdiv( $timeout, 2 ),
		),
	)
);
nva_ok( $s3 && (int) $s3['id'] !== (int) $s1['id'] && (int) $s1['id'] === ( $both['then']['id'] ?? 0 ) && (int) $s3['id'] === ( $both['now']['id'] ?? 0 ) && ! isset( $both['gap'] ), 'a returning visitor: each time finds the visit of that moment, none between them' );
$db->update( DB::table( 'sessions' ), array( 'bot_score' => Bot::threshold() ), array( 'id' => $s3['id'] ) );
$bot = Visits::find(
	array(
		1 => array(
			'visitor' => $ref,
			'time'    => $now,
		),
	)
);
nva_ok( true === ( $bot[1]['automated'] ?? null ), 'a visit scored at the threshold is automated' );

WP_CLI::log( '== Dashboard links' );
$base = admin_url( 'admin.php?page=' . Admin::SLUG );
nva_ok( $base === apply_filters( 'nemvo_analytics_dashboard_url', '', array() ), 'no arguments: the dashboard' );
nva_ok( $base . '#traffic=all&visit=42' === Visits::url( array( 'visit' => 42 ) ), 'a visit: all traffic, so an automated visit opens too' );
nva_ok( $base . '#from=2026-12-01&to=2026-12-11' === Visits::url( array( 'from' => '2026-12-01', 'to' => '2026-12-11', 'traffic' => 'human' ) ), 'a date range, human traffic as the default' );
nva_ok( $base . '#from=2026-12-11&to=2026-12-11&traffic=bot' === Visits::url( array( 'day' => '2026-12-11', 'traffic' => 'bot' ) ), 'a day, automated traffic' );
nva_ok( $base === Visits::url( array( 'day' => '11/12/2026', 'traffic' => 'everything', 'visit' => 'x' ) ), 'nonsense is left out' );
$f = Visits::url(
	array(
		'filters' => array(
			array(
				'd' => 'company',
				'v' => 'Example & Co AB',
			),
			array(
				'd' => 'country',
				'o' => 'is_not',
				'v' => 'SE',
			),
			array(
				'd' => 'Bad Dim',
				'v' => 'x',
			),
			array( 'd' => 'city' ),
			'nonsense',
		),
	)
);
parse_str( (string) wp_parse_url( $f, PHP_URL_FRAGMENT ), $parts );
nva_ok( 0 === strpos( $f, $base . '#f=' ) && array(
	array(
		'd' => 'company',
		'o' => 'is',
		'v' => 'Example & Co AB',
	),
	array(
		'd' => 'country',
		'o' => 'is_not',
		'v' => 'SE',
	),
) === json_decode( $parts['f'] ?? '', true ), 'filters as the dashboard reads them, encoded: ' . $f );
nva_ok( false === strpos( $f, ' ' ) && false === strpos( $f, '"' ), 'no spaces or quotes in the link' );

// Clean up.
DB::drop( 'local' );
$wpdb->prefix = $saved['prefix'];
$_SERVER      = $saved['server'];
wp_set_current_user( $saved['user'] );
update_option( Settings::OPTION, $saved['settings'] );
Settings::flush();
if ( false === $saved['storage'] ) {
	delete_option( DB::STORAGE_OPTION );
} else {
	update_option( DB::STORAGE_OPTION, $saved['storage'] );
}
$known = get_option( DB::SCHEMA_OPTION );
foreach ( (array) $known as $sig => $v ) {
	if ( false !== strpos( (string) $sig, 'nvatest_' ) ) {
		unset( $known[ $sig ] );
	}
}
update_option( DB::SCHEMA_OPTION, $known );

WP_CLI::log( sprintf( '%d passed, %d failed', $GLOBALS['nva_pass'], $GLOBALS['nva_fail'] ) );
if ( $GLOBALS['nva_fail'] ) {
	WP_CLI::halt( 1 );
}
