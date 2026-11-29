<?php
// Pins the WP Migrate keep list (0.1.12).
//
// A database push from Local to live on November 29, 2026 replaced live's
// shared secret and every push after it got a 401. WP Migrate keeps the
// destination's own options named in wpmdb_preserved_options. These tests check
// the list holds this site's pairing and identity, never drops WP Migrate's own
// entries, and is registered on a request the plugin otherwise ignores.
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'BSREP_FILE', dirname( __DIR__ ) . '/bs-site-report.php' );
define( 'BSREP_DIR', dirname( __DIR__ ) . '/' );
define( 'BSREP_VERSION', 'test' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );

$GLOBALS['filters'] = array();
function add_filter( $hook, $cb, $p = 10, $a = 1 ) { $GLOBALS['filters'][ $hook ][] = $cb; return true; }
function add_action( $hook, $cb, $p = 10, $a = 1 ) { return add_filter( $hook, $cb, $p, $a ); }
function is_admin() { return false; }
function wp_doing_cron() { return false; }
function plugin_basename( $f ) { return 'bs-site-report/bs-site-report.php'; }
function get_option( $k, $d = false ) { return $d; }

require_once BSREP_DIR . 'includes/class-bsrep-push.php';
require_once BSREP_DIR . 'includes/class-bsrep-watcher.php';
require_once BSREP_DIR . 'includes/class-bsrep-scanner.php';
require_once BSREP_DIR . 'includes/class-bsrep-updater.php';
require_once BSREP_DIR . 'includes/class-bsrep-plugin.php';

$fail = 0;
function check( $label, $got, $want ) {
	global $fail;
	if ( $got === $want ) { printf( "  ok    %s\n", $label ); return; }
	$fail++;
	printf( "  FAIL  %s\n        want: %s\n        got : %s\n", $label, var_export( $want, true ), var_export( $got, true ) );
}

// WP Migrate 2.7.12's own list, Common/Sql/Table.php, get_preserved_options_queries().
$wpmdb = array( 'wpmdb_settings', 'wpmdb_error_log', 'wpmdb_schema_version', 'upload_path', 'upload_url_path', 'blog_public', 'wpmdb_migration_options', 'wpmdb_migration_state', 'wpmdb_remote_response', 'wpmdb_recent_migrations', 'wpmdb_saved_profiles', 'wpmdb_remote_migration_state' );

$kept = Bsrep_Plugin::keep_on_migrate( $wpmdb );

echo "The list\n";
foreach ( array( 'bsrep_shared_secret', 'bsrep_endpoint_url', 'bsrep_last_push', 'bsrep_version_map', 'bsrep_installed_at', 'bsrep_scan_result', 'bsrep_scan_state' ) as $name ) {
	check( "keeps $name", in_array( $name, $kept, true ), true );
}
check( 'keeps every one of WP Migrate\'s own', array_values( array_intersect( $wpmdb, $kept ) ), $wpmdb );
check( 'blog_public still kept', in_array( 'blog_public', $kept, true ), true );
check( 'adds exactly seven', count( $kept ), count( $wpmdb ) + 7 );
check( 'no duplicates when run twice', count( Bsrep_Plugin::keep_on_migrate( $kept ) ), count( $kept ) );
check( 'does not keep the schema version (it follows the events table)', in_array( 'bsrep_schema_version', $kept, true ), false );
check( 'a list is returned as a list', array_keys( $kept ) === range( 0, count( $kept ) - 1 ), true );
check( 'something odd from another plugin goes back untouched', Bsrep_Plugin::keep_on_migrate( 'odd' ), 'odd' );
check( 'null goes back untouched', Bsrep_Plugin::keep_on_migrate( null ), null );

echo "Registration\n";
Bsrep_Plugin::instance()->init();
$cbs = $GLOBALS['filters']['wpmdb_preserved_options'] ?? array();
check( 'registered on a request that is not admin, cron or CLI', count( $cbs ), 1 );
check( 'and it is keep_on_migrate', $cbs[0] ?? null, array( 'Bsrep_Plugin', 'keep_on_migrate' ) );

echo "\n";
if ( $fail ) {
	printf( "%d failed\n", $fail );
	exit( 1 );
}
echo "all passed\n";
