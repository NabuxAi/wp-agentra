<?php
// HTML page cache checks without bootstrapping WordPress: which requests may
// touch the cache, which responses may be saved, and how wp-config.php is edited.
$root = str_replace( '\\', '/', sys_get_temp_dir() ) . '/digiwp-page-cache-' . bin2hex( random_bytes( 8 ) );
mkdir( $root . '/wp-content/cache/digiwp-html', 0700, true );
define( 'ABSPATH', $root . '/' );
define( 'WP_CONTENT_DIR', $root . '/wp-content' );
define( 'CB_PLUGIN_FILE', __FILE__ );
define( 'CB_VERSION', '0.0.0' );
define( 'DAY_IN_SECONDS', 86400 );
$GLOBALS['opts'] = array( 'cb_page_cache' => array( 'enabled' => true, 'ttl' => 60 ) );
$GLOBALS['is']   = array();
function add_action( ...$a ) {}
function add_filter( ...$a ) {}
function apply_filters( $tag, $value ) { return array_key_exists( $tag, $GLOBALS['filters'] ?? array() ) ? $GLOBALS['filters'][ $tag ] : $value; }
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function home_url( $p = '' ) { return 'https://shop.test' . $p; }
function wp_parse_url( $u, $part = -1 ) { return parse_url( $u, $part ); }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0755, true ); }
function untrailingslashit( $v ) { return rtrim( $v, '/' ); }
function trailingslashit( $v ) { return rtrim( $v, '/' ) . '/'; }
function wc_get_page_id( $p ) { return array( 'cart' => 5, 'checkout' => 6, 'myaccount' => 7 )[ $p ]; }
function get_permalink( $id ) { return 'https://shop.test/' . array( 5 => rawurlencode( 'سبد-خرید' ) . '/', 6 => 'checkout/', 7 => 'account/' )[ $id ]; }
function did_action( $a ) { return 1; }
function is_singular() { return false; }
foreach ( array( 'is_user_logged_in', 'is_404', 'is_search', 'is_feed', 'is_preview', 'is_customize_preview', 'is_robots', 'is_cart' ) as $fn ) {
	eval( "function $fn() { return ! empty( \$GLOBALS['is']['$fn'] ); }" );
}
function check( $v, $label ) { if ( ! $v ) { fwrite( STDERR, "FAIL: $label\n" ); exit( 1 ); } echo "PASS: $label\n"; }

// The exact implementation, not a copy of it.
$source = str_replace( "\r\n", "\n", file_get_contents( dirname( __DIR__ ) . '/wp-agentra.php' ) );
$start  = strpos( $source, "define( 'CB_PAGE_CACHE_OPTION'" );
$end    = strpos( $source, '/* ---- Generic WordPress + WooCommerce', $start );
check( false !== $start && false !== $end, 'page cache implementation exists' );
eval( substr( $source, $start, $end - $start ) );

$code = cb_cache_dropin_code( 60 );
token_get_all( $code, TOKEN_PARSE );
check( false !== strpos( $code, "define( 'DIGIWP_PAGE_CACHE', '0.0.0' )" ) && false === strpos( $code, '__CONFIG__' ), 'drop-in is generated and parses' );
eval( '?>' . $code ); // PHP_SAPI is cli here, so it defines its functions and serves nothing.
$c = cb_cache_dropin_config( 60 );

$guest = array( 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'shop.test', 'REQUEST_URI' => '/product/tea/', 'HTTPS' => 'on', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Chrome/140' );
$ask   = function ( $server = array(), $cookies = array() ) use ( $c, $guest ) { return digiwp_pc_request( $c, array_merge( $guest, $server ), $cookies ); };
check( is_array( $ask() ) && $ask()['store'], 'a guest page is cacheable' );
check( is_array( $ask( array(), array( '_ga' => 1, 'sbjs_first' => 1, 'wordpress_test_cookie' => 1 ) ) ), 'analytics cookies do not matter' );
foreach ( array( 'wordpress_logged_in_ab', 'wordpress_sec_ab', 'wp_woocommerce_session_ab', 'woocommerce_items_in_cart', 'woocommerce_recently_viewed', 'comment_author_cb_preview', 'wp-postpass_ab', 'PHPSESSID', 'wmc_current_currency' ) as $name ) {
	check( 'visitor' === $ask( array(), array( $name => 1 ) ), "a visitor with $name gets the live page" );
}
check( 'method' === $ask( array( 'REQUEST_METHOD' => 'POST' ) ), 'POST bypasses' );
check( 'auth' === $ask( array( 'HTTP_AUTHORIZATION' => 'Basic x' ) ), 'authorised request bypasses' );
check( 'host' === $ask( array( 'HTTP_HOST' => 'evil.test' ) ) && 'host' === $ask( array( 'HTTP_X_FORWARDED_HOST' => 'evil.test' ) ), 'another host cannot fill the cache' );
foreach ( array( 'DigiWP-Monitor/1.0', 'WordPress/6.8; https://shop.test', 'WPAgentraPerf/1.0' ) as $ua ) {
	check( 'monitor' === $ask( array( 'HTTP_USER_AGENT' => $ua ) ), "$ua sees the real site" );
}
foreach ( array( '/wp-admin/', '/wp-login.php', '/wp-json/wc/v3/products', '/feed/', '/sitemap.xml', '/' . rawurlencode( 'سبد-خرید' ) . '/', '/checkout/order-pay/9/', '/account/orders/', '/a/../b/', '//evil.test/' ) as $uri ) {
	check( 'path' === $ask( array( 'REQUEST_URI' => $uri ) ), "$uri bypasses" );
}
check( is_array( $ask( array( 'REQUEST_URI' => '/checkout-guide/' ) ) ), 'a page that only starts like checkout is cacheable' );
check( 'query' === $ask( array( 'REQUEST_URI' => '/?add-to-cart=5' ) ) && 'query' === $ask( array( 'REQUEST_URI' => '/?utm_source=a&s=tea' ) ), 'query strings bypass' );
$tagged = $ask( array( 'REQUEST_URI' => '/product/tea/?utm_source=%22%3E&gclid=1' ) );
check( $tagged['key'] === $ask()['key'] && ! $tagged['store'], 'a campaign link may read a saved page but never create one' );
check( $ask( array( 'HTTP_USER_AGENT' => 'iPhone Mobile' ) )['key'] !== $ask()['key'] && $ask( array( 'HTTPS' => '' ) )['key'] !== $ask()['key'], 'phones and plain http have their own copies' );
check( $ask( array( 'REQUEST_URI' => '/%DA%86%D8%A7%DB%8C/' ) )['key'] === $ask( array( 'REQUEST_URI' => '/%da%86%d8%a7%db%8c/' ) )['key'], 'Persian addresses match in either letter case' );

$html = '<!DOCTYPE html><html><body>' . str_repeat( 'x', 400 ) . '</body></html>';
$type = 'Content-Type: text/html; charset=UTF-8';
$why  = function ( $headers = array(), $body = null, $status = 200 ) use ( $c, $html, $type ) { return digiwp_pc_refusal( $c, null === $body ? $html : $body, $status, array_merge( array( $type ), $headers ) ); };
check( '' === $why(), 'a complete guest page is saved' );
check( '-' === $why( array(), null, 503 ) && 'incomplete' === $why( array(), '<html>cut off' . str_repeat( 'x', 400 ) ), 'errors and half pages are not saved' );
check( 'cookie:wp_woocommerce_session_a' === $why( array( 'Set-Cookie: wp_woocommerce_session_a=secret; path=/' ) ), 'a response that sets a session is not saved, and its value is not recorded' );
check( '' === $why( array( 'Set-Cookie: pll_language=fa; path=/' ) ), 'a language cookie does not block the page' );
check( 'no-store' === $why( array( 'Cache-Control: no-cache, no-store, private' ) ) && 'compressed' === $why( array( 'Content-Encoding: gzip' ) ), 'no-store and compressed pages are not saved' );
foreach ( array( 'is_user_logged_in', 'is_404', 'is_cart' ) as $fn ) {
	$GLOBALS['is'] = array( $fn => true );
	check( '-' === $why(), "$fn is not saved" );
}
$GLOBALS['is'] = array();

// Saved pages, and a change made while a page is being rendered.
$r    = $ask();
$file = digiwp_pc_file( $c, $r['key'] );
mkdir( dirname( $file ), 0755, true );
$save = function ( $created ) use ( $file, $html ) { file_put_contents( $file, json_encode( array( 'created' => $created, 'url' => 'https://shop.test/product/tea/', 'mobile' => false, 'etag' => 'e', 'size' => strlen( $html ), 'headers' => array() ) ) . "\n" . $html ); };
$save( microtime( true ) );
check( digiwp_pc_read( $file )['body'] === $html, 'a saved page reads back whole' );
file_put_contents( $file, substr( file_get_contents( $file ), 0, -5 ) );
check( null === digiwp_pc_read( $file ), 'a truncated file is never served' );
$began = microtime( true );
usleep( 2000 );
cb_cache_purge_url( 'https://shop.test/product/tea/' );
check( ! is_file( $file ) && digiwp_pc_purged_at( $c, $r['key'] ) > $began, 'a page that began before its product changed cannot be saved after it' );
check( 0.0 === digiwp_pc_purged_at( $c, $ask( array( 'REQUEST_URI' => '/' ) )['key'] ), 'dropping one page leaves the others' );
check( false === cb_cache_purge_url( 'https://evil.test/product/tea/' ), 'an address on another site is refused' );
$began = microtime( true );
usleep( 2000 );
check( cb_cache_stamp() && digiwp_pc_purged_at( $c, $ask( array( 'REQUEST_URI' => '/' ) )['key'] ) > $began, 'one stamp makes every older page out of date' );
check( digiwp_pc_lock( $file ) && ! digiwp_pc_lock( $file ), 'one request rebuilds an expired page' );

// One saved page per currency, for a shop that prices by country.
$rule = array( 'values' => array( 'OMR', 'AED', 'USD' ), 'cookie' => 'shop_currency', 'header' => 'HTTP_CF_IPCOUNTRY', 'map' => array( 'OM' => 'OMR', 'AE' => 'AED' ), 'default' => 'USD' );
$GLOBALS['filters'] = array( 'digiwp_cache_vary' => $rule, 'digiwp_cache_harmless_cookies' => array( 'shop_lang' ), 'digiwp_cache_same_page_urls' => array( 'https://shop.test/ar/product/tea/' ) );
$plain = $ask()['key'];
$c     = cb_cache_dropin_config( 60 );
$from  = function ( $country, $cookies = array(), $uri = '/product/tea/' ) use ( &$c, $guest ) { return digiwp_pc_request( $c, array_merge( $guest, array( 'HTTP_CF_IPCOUNTRY' => $country, 'REQUEST_URI' => $uri ) ), $cookies ); };
check( 3 === count( array_unique( array( $from( 'OM' )['key'], $from( 'AE' )['key'], $from( 'FR' )['key'] ) ) ) && $from( 'FR' )['key'] === $from( 'US' )['key'], 'each currency has its own page, shared by its countries' );
check( $from( 'FR', array( 'shop_currency' => 'omr' ) )['key'] === $from( 'OM' )['key'], 'the currency a visitor chose wins over the country' );
check( 'variant' === $from( '' ) && 'variant' === $from( 'OM', array( 'shop_currency' => 'XXX' ) ), 'an unknown currency gets the live page' );
check( '' === digiwp_pc_refusal( $c, $html, 200, array( $type, 'Set-Cookie: shop_lang=en' ) ) && 0 === strpos( digiwp_pc_refusal( $c, $html, 200, array( $type, 'Set-Cookie: shop_currency=OMR' ) ), 'cookie:' ), 'only the cookie the site named is harmless' );
cb_cache_purge_url( 'https://shop.test/product/tea/' );
foreach ( array( 'OM', 'AE', 'FR' ) as $country ) {
	check( digiwp_pc_purged_at( $c, $from( $country )['key'] ) > $began && is_file( substr( digiwp_pc_file( $c, $from( $country, array(), '/ar/product/tea/' )['key'] ), 0, -5 ) . '.purged' ), "a stock change drops the $country page in both languages" );
}
foreach ( array( array( 'default' => 'EUR' ), array( 'header' => '' ), array( 'map' => array( 'FR' => 'EUR' ) ) ) as $broken ) {
	$GLOBALS['filters']['digiwp_cache_vary'] = array_merge( $rule, $broken );
	$c = cb_cache_dropin_config( 60 );
	check( 'variant' === $from( 'OM' ), 'an incomplete rule switches the cache off' );
}
$GLOBALS['filters'] = array();
$c = cb_cache_dropin_config( 60 );
check( $ask()['key'] === $plain, 'other sites keep their single page' );

// wp-config.php.
foreach ( array(
	'plain'     => "<?php\ndefine( 'DB_NAME', 'x' );\n",
	'windows'   => "<?php\r\n/** docs */\r\ndefine( 'DB_NAME', 'x' );\r\n",
	'was false' => "<?php\ndefine('WP_CACHE', false);\ndefine( 'DB_NAME', 'x' );\n",
) as $label => $src ) {
	$on = cb_cache_config_edit( $src, true );
	check( $on !== $src && 1 === substr_count( $on, "define( 'WP_CACHE', true );" ) && cb_cache_config_edit( $on, true ) === $on, "wp-config ($label): switched on once" );
	$off = cb_cache_config_edit( $on, false );
	check( str_replace( "define( 'WP_CACHE', false );", "define('WP_CACHE', false);", $off ) === $src, "wp-config ($label): switched off restores it" );
}
$own = "<?php\ndefine( 'WP_CACHE', true );\n";
check( cb_cache_config_edit( $own, true ) === $own && cb_cache_config_edit( $own, false ) === $own, 'a WP_CACHE line the owner wrote is left alone' );
check( null === cb_cache_config_edit( "<?php\nif (", true ) && null === cb_cache_config_edit( 'no php here', true ), 'a file that would not parse is refused' );
file_put_contents( $root . '/wp-config.php', $own );
check( cb_cache_replace_file( $root . '/wp-config.php', $own . "// x\n" ) && array( 'wp-config.php' ) === array_values( preg_grep( '~\.php$~', scandir( $root ) ) ), 'replacing wp-config.php leaves no copy behind' );

cb_cache_sweep( true );
check( array() === cb_cache_files() && array() === cb_cache_files( 'purged' ), 'switching off removes every saved page' );
echo "Page cache checks passed.\n";
