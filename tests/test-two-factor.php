<?php
// Exercises security.two_factor through Bsrep_Security::collect() (0.1.14).
//
// WP 2FA is matched by its main file name, wp-2fa.php, in any folder, because
// the premium build installs as wp-2fa-premium/wp-2fa.php. On biscuitstudios.com
// that read as "no two-factor plugin" until 0.1.14.
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['opts']      = array();
$GLOBALS['site_opts'] = array();
$GLOBALS['multisite'] = false;
$GLOBALS['meta_keys'] = array();

function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function get_site_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['site_opts'] ) ? $GLOBALS['site_opts'][ $k ] : $d; }
function is_multisite() { return $GLOBALS['multisite']; }
function is_plugin_active( $f ) { return in_array( $f, (array) get_option( 'active_plugins', array() ), true ); }
function count_users() { return array( 'total_users' => 2, 'avail_roles' => array( 'administrator' => 2 ) ); }
function wp_roles() {
	return new class() {
		public function get_role( $r ) { return (object) array( 'capabilities' => array( 'edit_posts' => true ) ); }
	};
}
function is_ssl() { return true; }
function home_url() { return 'https://example.test/'; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }

// Three users have finished setting up WP 2FA; one has Two Factor.
class WP_User_Query {
	private $key;
	public function __construct( $args ) { $this->key = $args['meta_key']; $GLOBALS['meta_keys'][] = $this->key; }
	public function get_total() { return array( 'wp_2fa_enabled_methods' => 3, '_two_factor_enabled_providers' => 1 )[ $this->key ] ?? 0; }
}

require_once dirname( __DIR__ ) . '/includes/class-bsrep-security.php';

$fail = 0;
function check( $label, $got, $want ) {
	global $fail;
	if ( $got === $want ) { printf( "  ok    %s\n", $label ); return; }
	$fail++;
	printf( "  FAIL  %s\n        want: %s\n        got : %s\n", $label, var_export( $want, true ), var_export( $got, true ) );
}

function tf( array $active, $multisite = false, array $network = array() ) {
	$GLOBALS['opts']      = array( 'active_plugins' => $active );
	$GLOBALS['multisite'] = $multisite;
	$GLOBALS['site_opts'] = array( 'active_sitewide_plugins' => $network );
	$GLOBALS['meta_keys'] = array();
	return ( new Bsrep_Security() )->collect()['two_factor'];
}

$others = array( 'akismet/akismet.php', 'gravityforms/gravityforms.php' );

echo "Standard folder\n";
$t = tf( array_merge( $others, array( 'wp-2fa/wp-2fa.php' ) ) );
check( 'enabled', $t['enabled'], true );
check( 'plugin', $t['plugin'], 'WP 2FA' );
check( 'plugin_file is the matched path', $t['plugin_file'], 'wp-2fa/wp-2fa.php' );
check( 'users counted', $t['users_configured'], 3 );
check( 'keys', array_keys( $t ), array( 'plugin', 'plugin_file', 'enabled', 'users_configured', 'note' ) );

echo "Premium folder\n";
$t = tf( array_merge( $others, array( 'wp-2fa-premium/wp-2fa.php' ) ) );
check( 'enabled', $t['enabled'], true );
check( 'plugin', $t['plugin'], 'WP 2FA' );
check( 'plugin_file is the premium path', $t['plugin_file'], 'wp-2fa-premium/wp-2fa.php' );
check( 'users counted, not left null', $t['users_configured'], 3 );
check( 'counted from the WP 2FA meta key', $GLOBALS['meta_keys'], array( 'wp_2fa_enabled_methods' ) );

echo "Inactive\n";
$t = tf( $others );
check( 'enabled false', $t['enabled'], false );
check( 'plugin null', $t['plugin'], null );
check( 'plugin_file null', $t['plugin_file'], null );
check( 'users_configured null, not 0', $t['users_configured'], null );
check( 'note gives the reason', (bool) strpos( $t['note'], 'no setup count to read' ), true );
check( 'nothing counted', $GLOBALS['meta_keys'], array() );
check( 'empty active_plugins: not found', tf( array() )['enabled'], false );
$GLOBALS['opts'] = array();
check( 'missing active_plugins: not found', ( new Bsrep_Security() )->collect()['two_factor']['enabled'], false );

echo "Look-alike file names\n";
check( 'my-wp-2fa/my-wp-2fa.php is not WP 2FA', tf( array( 'my-wp-2fa/my-wp-2fa.php' ) )['enabled'], false );
check( 'wp-2fa/wp-2fa-addon.php is not WP 2FA', tf( array( 'wp-2fa/wp-2fa-addon.php' ) )['enabled'], false );
check( 'wp-2fa.php.bak is not WP 2FA', tf( array( 'wp-2fa/wp-2fa.php.bak' ) )['enabled'], false );
check( 'Two Factor stays an exact path', tf( array( 'other/two-factor.php' ) )['enabled'], false );
$t = tf( array( 'two-factor/two-factor.php' ) );
check( 'Two Factor exact path still found', array( $t['plugin'], $t['users_configured'] ), array( 'Two Factor', 1 ) );

echo "Network and order\n";
$t = tf( $others, true, array( 'wp-2fa-premium/wp-2fa.php' => 1700000000 ) );
check( 'network-active premium found on multisite', $t['plugin_file'], 'wp-2fa-premium/wp-2fa.php' );
check( 'network list ignored on a single site', tf( $others, false, array( 'wp-2fa-premium/wp-2fa.php' => 1 ) )['enabled'], false );
$t = tf( array( 'two-factor/two-factor.php', 'wp-2fa-premium/wp-2fa.php' ) );
check( 'both active: list order wins, WP 2FA first', $t['plugin'], 'WP 2FA' );

echo "\n";
if ( $fail ) {
	printf( "%d failed\n", $fail );
	exit( 1 );
}
echo "all passed\n";
