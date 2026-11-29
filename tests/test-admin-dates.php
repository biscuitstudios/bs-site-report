<?php
// Pins how "What has been recorded" prints dates (0.1.13).
//
// Jason, November 29, 2026: the same format as WordPress, like "November 29,
// 2026 10:03 AM". So every stored UTC value goes through wp_date() with the
// site's date_format and time_format, in the site's timezone. A value in
// neither stored shape is printed as it is, never as a wrong date.
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['opts'] = array( 'date_format' => 'F j, Y', 'time_format' => 'g:i A' );
$GLOBALS['tz']   = 'America/New_York';
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
// Same contract as core: a Unix timestamp, shown in the site timezone.
function wp_date( $format, $ts ) {
	return ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( new DateTimeZone( $GLOBALS['tz'] ) )->format( $format );
}

require_once dirname( __DIR__ ) . '/includes/class-bsrep-admin.php';

$fail = 0;
function check( $label, $got, $want ) {
	global $fail;
	if ( $got === $want ) { printf( "  ok    %s\n", $label ); return; }
	$fail++;
	printf( "  FAIL  %s\n        want: %s\n        got : %s\n", $label, var_export( $want, true ), var_export( $got, true ) );
}

function d( $v ) { return Bsrep_Admin::display_date( $v ); }

echo "Stored shapes\n";
check( 'MySQL UTC (oldest event, last scan) in site time', d( '2026-11-29 15:03:00' ), 'November 29, 2026 10:03 AM' );
check( 'ISO 8601 UTC (last push) in site time', d( '2026-11-29T14:04:19+00:00' ), 'November 29, 2026 9:04 AM' );
check( 'ISO 8601 with another offset honors it', d( '2026-11-29T10:03:00-05:00' ), 'November 29, 2026 10:03 AM' );
check( 'crosses midnight into the previous day', d( '2026-11-30 03:30:00' ), 'November 29, 2026 10:30 PM' );
check( 'daylight saving applied in July', d( '2026-07-04 16:00:00' ), 'July 4, 2026 12:00 PM' );

echo "Follows Settings, General\n";
$GLOBALS['opts'] = array( 'date_format' => 'Y-m-d', 'time_format' => 'H:i' );
check( 'other date and time formats', d( '2026-11-29 15:03:00' ), '2026-11-29 10:03' );
$GLOBALS['opts'] = array();
check( 'WordPress defaults when unset', d( '2026-11-29 15:03:00' ), 'November 29, 2026 10:03 am' );
$GLOBALS['opts'] = array( 'date_format' => 'F j, Y', 'time_format' => 'g:i A' );
$GLOBALS['tz']   = 'UTC';
check( 'a UTC site shows UTC', d( '2026-11-29 15:03:00' ), 'November 29, 2026 3:03 PM' );
$GLOBALS['tz'] = 'America/New_York';

echo "Never a wrong date\n";
check( 'garbage printed as it is', d( 'not a date' ), 'not a date' );
check( 'a loose phrase strtotime would accept, printed as it is', d( 'next tuesday' ), 'next tuesday' );
check( 'an impossible date printed as it is', d( '2026-02-30 10:00:00' ), '2026-02-30 10:00:00' );
check( 'a date with no time printed as it is', d( '2026-11-29' ), '2026-11-29' );
check( 'empty stays empty', d( '' ), '' );
check( 'null becomes empty', d( null ), '' );

echo "\n";
if ( $fail ) {
	printf( "%d failed\n", $fail );
	exit( 1 );
}
echo "all passed\n";
