<?php
/**
 * Lets other code on the site link what a visitor did to the visit in the dashboard.
 *
 * A plugin that records something a visitor does (a form sent, a download, a search) can keep the
 * visitor reference of that request and later find the visit it belongs to, with a link that
 * opens the visit in the dashboard:
 *
 *     $visitor = apply_filters( 'nemvo_analytics_current_visitor', '' );   // when it happens
 *     $visits  = apply_filters( 'nemvo_analytics_find_visits', array(), array( 7 => array( 'visitor' => $visitor, 'time' => $timestamp ) ) );
 *     $url     = apply_filters( 'nemvo_analytics_dashboard_url', '', array( 'visit' => $visits[7]['id'] ) );
 *
 * The reference is the same anonymous code the plugin stores with each visit (a hash of the IP
 * address and the browser with a salt that changes every day by default), never the IP address.
 * It is empty when this request is not tracked: tracking off, an excluded role or address, or a
 * DNT/GPC signal when those are respected. Finding visits works later too, also when the queue
 * stores visits with a delay; it needs the time the reference was taken.
 *
 * @package NemvoAnalytics
 */

namespace NemvoAnalytics;

defined( 'ABSPATH' ) || exit;

/**
 * Visitor references, visits and links to them.
 */
class Visits {

	/**
	 * How far a visit may start after the reference was taken (the page view can be stored a
	 * moment later than the request that took the reference), in seconds.
	 */
	const START_SLACK = 120;

	/**
	 * Registers the filters.
	 */
	public static function init() {
		add_filter( 'nemvo_analytics_current_visitor', array( __CLASS__, 'filter_current' ) );
		add_filter( 'nemvo_analytics_find_visits', array( __CLASS__, 'filter_find' ), 10, 2 );
		add_filter( 'nemvo_analytics_dashboard_url', array( __CLASS__, 'filter_url' ), 10, 2 );
		add_filter( 'nemvo_analytics_geo_credit', array( Geo::class, 'filter_credit' ) );
	}

	/**
	 * The visitor reference of the current request.
	 *
	 * @return string 16 hex characters, or '' when this request is not tracked.
	 */
	public static function current() {
		if ( ! Tracker::should_track() || Privacy::opted_out() ) {
			return '';
		}
		$ip = Privacy::client_ip();
		if ( '' === $ip || Privacy::ip_excluded( $ip ) ) {
			return '';
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 512 ) : '';
		return Privacy::visitor_hash( $ip, $ua );
	}

	/**
	 * The visits that references belong to.
	 *
	 * @param array $refs Key => array( 'visitor' => reference, 'time' => Unix time it was taken ).
	 * @return array Key => visit (id, started, pages, country, region, city, company, network,
	 *               org, automated, score, url), only for the references a visit was found for.
	 */
	public static function find( array $refs ) {
		$wanted = array();
		$times  = array();
		foreach ( $refs as $key => $ref ) {
			$visitor = is_array( $ref ) && isset( $ref['visitor'] ) ? strtolower( (string) $ref['visitor'] ) : '';
			$time    = is_array( $ref ) && isset( $ref['time'] ) && is_numeric( $ref['time'] ) ? (int) $ref['time'] : 0;
			if ( ! preg_match( '/^[a-f0-9]{16}$/', $visitor ) || $time <= 0 ) {
				continue;
			}
			$wanted[ $key ] = array( $visitor, $time );
			$times[]        = $time;
		}
		$db = $wanted ? DB::conn() : null;
		if ( ! $db ) {
			return array();
		}
		$timeout  = max( 5, (int) Settings::get( 'session_timeout' ) ) * MINUTE_IN_SECONDS;
		$visitors = array_values( array_unique( wp_list_pluck( $wanted, 0 ) ) );
		$s        = DB::table( 'sessions' );
		$marks    = implode( ',', array_fill( 0, count( $visitors ), '%s' ) );
		$args     = array_merge( $visitors, array( self::local( max( $times ) + self::START_SLACK ), self::local( min( $times ) - $timeout ) ) );
		$rows     = $db->get_results( $db->prepare( "SELECT id, visitor, started_at, last_seen, pageviews, country, region, city, company, network, org, bot_score FROM `$s` WHERE visitor IN ($marks) AND started_at <= %s AND last_seen >= %s ORDER BY started_at DESC", $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery -- table name from DB::table(), one placeholder per visitor.
		$by       = array();
		foreach ( (array) $rows as $row ) {
			$by[ $row['visitor'] ][] = $row;
		}
		$threshold = Bot::threshold();
		$out       = array();
		foreach ( $wanted as $key => $ref ) {
			list( $visitor, $time ) = $ref;
			$latest_start           = self::local( $time + self::START_SLACK );
			$earliest_seen          = self::local( $time - $timeout );
			foreach ( isset( $by[ $visitor ] ) ? $by[ $visitor ] : array() as $row ) {
				// The newest visit that had started by then and was still going.
				if ( $row['started_at'] <= $latest_start && $row['last_seen'] >= $earliest_seen ) {
					$out[ $key ] = array(
						'id'        => (int) $row['id'],
						'started'   => (string) $row['started_at'],
						'pages'     => (int) $row['pageviews'],
						'country'   => (string) $row['country'],
						'region'    => (string) $row['region'],
						'city'      => (string) $row['city'],
						'company'   => (string) $row['company'],
						'network'   => (string) $row['network'],
						'org'       => (string) $row['org'],
						'automated' => (int) $row['bot_score'] >= $threshold,
						'score'     => (int) $row['bot_score'],
						'url'       => self::url(
							array(
								'visit' => (int) $row['id'],
								'day'   => substr( (string) $row['started_at'], 0, 10 ),
							)
						),
					);
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * A link to the dashboard.
	 *
	 * @param array $args visit (id: opens that visit), day or from/to (Y-m-d, site time),
	 *                    traffic (human, bot or all; default all with a visit), filters
	 *                    (list of array( 'd' => dimension, 'o' => is|is_not|contains, 'v' => value )).
	 * @return string
	 */
	public static function url( array $args = array() ) {
		$hash  = array();
		$valid = '/^\d{4}-\d{2}-\d{2}$/';
		$from  = isset( $args['from'] ) ? (string) $args['from'] : ( isset( $args['day'] ) ? (string) $args['day'] : '' );
		$to    = isset( $args['to'] ) ? (string) $args['to'] : ( isset( $args['day'] ) ? (string) $args['day'] : $from );
		if ( preg_match( $valid, $from ) && preg_match( $valid, $to ) ) {
			$hash['from'] = $from;
			$hash['to']   = $to;
		}
		$visit   = isset( $args['visit'] ) ? absint( $args['visit'] ) : 0;
		$traffic = isset( $args['traffic'] ) ? (string) $args['traffic'] : ( $visit ? 'all' : '' );
		if ( in_array( $traffic, array( 'bot', 'all' ), true ) ) {
			$hash['traffic'] = $traffic;
		}
		$filters = array();
		foreach ( isset( $args['filters'] ) && is_array( $args['filters'] ) ? $args['filters'] : array() as $filter ) {
			if ( is_array( $filter ) && isset( $filter['d'], $filter['v'] ) && is_scalar( $filter['v'] ) && preg_match( '/^[a-z_]{1,20}$/', (string) $filter['d'] ) ) {
				$filters[] = array(
					'd' => (string) $filter['d'],
					'o' => isset( $filter['o'] ) && in_array( $filter['o'], array( 'is', 'is_not', 'contains' ), true ) ? $filter['o'] : 'is',
					'v' => (string) $filter['v'],
				);
			}
		}
		if ( $filters ) {
			$hash['f'] = wp_json_encode( array_slice( $filters, 0, 10 ) );
		}
		if ( $visit ) {
			$hash['visit'] = (string) $visit;
		}
		$url = admin_url( 'admin.php?page=' . Admin::SLUG );
		return $hash ? $url . '#' . http_build_query( $hash, '', '&', PHP_QUERY_RFC3986 ) : $url;
	}

	/**
	 * Filter callback: the current request's visitor reference.
	 *
	 * @param string $visitor What an earlier callback gave.
	 * @return string
	 */
	public static function filter_current( $visitor = '' ) {
		$mine = self::current();
		return '' !== $mine ? $mine : (string) $visitor;
	}

	/**
	 * Filter callback: visits for references.
	 *
	 * @param array $found What an earlier callback found.
	 * @param array $refs  References.
	 * @return array
	 */
	public static function filter_find( $found, $refs = array() ) {
		return ( is_array( $found ) ? $found : array() ) + self::find( is_array( $refs ) ? $refs : array() );
	}

	/**
	 * Filter callback: a dashboard link.
	 *
	 * @param string $url  What an earlier callback gave.
	 * @param array  $args See url().
	 * @return string
	 */
	public static function filter_url( $url, $args = array() ) {
		return self::url( is_array( $args ) ? $args : array() );
	}

	/**
	 * A Unix time as the site-local datetime the tables use.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private static function local( $time ) {
		return wp_date( 'Y-m-d H:i:s', $time );
	}
}
