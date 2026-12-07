<?php
// Standalone behavioral regression tests with narrow WordPress API doubles.
// No credentials, live site or database required.
define( 'ABSPATH', __DIR__ );
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function rest_url( $path ) { return home_url( '/wp-json/' . $path ); }
function admin_url( $path ) { return home_url( '/wp-admin/' . $path ); }
function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
function wp_unslash( $value ) { return stripslashes( $value ); }
function trailingslashit( $value ) { return rtrim( $value, '/' ) . '/'; }
function untrailingslashit( $value ) { return rtrim( $value, '/' ); }
function esc_url_raw( $url ) { return $url; }
function plugin_basename( $file ) { return basename( dirname( $file ) ) . '/' . basename( $file ); }
function current_user_can( $cap, ...$args ) { return in_array( $cap, $GLOBALS['caps'], true ); }
function get_current_user_id() { return 42; }
function get_post_type_object( $name ) {
	return (object) array( 'cap' => (object) array(
		'edit_posts' => 'edit_' . $name . 's',
		'edit_others_posts' => 'edit_others_' . $name . 's',
		'edit_published_posts' => 'edit_published_' . $name . 's',
	) );
}
function sanitize_text_field( $value ) { return $value; }
function wp_check_invalid_utf8( $text ) { return preg_match( '//u', $text ) ? $text : ''; }
class WP_REST_Request {
	private $route;
	function __construct( $route ) { $this->route = $route; }
	function get_route() { return $this->route; }
}
class WP_Query {
	public $posts = array();
	function __construct( $args ) {
		$GLOBALS['query_args'] = $args;
		// Simulate 20 newer posts owned by another author, plus an older own post.
		$rows = array_fill( 0, 20, (object) array( 'ID' => 5, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Other', 'post_author' => 9 ) );
		$rows[] = (object) array( 'ID' => 42, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Own', 'post_author' => 42 );
		if ( isset( $args['author'] ) ) {
			$rows = array_values( array_filter( $rows, function ( $row ) use ( $args ) { return $row->post_author === $args['author']; } ) );
		}
		$this->posts = array_slice( $rows, ( $args['paged'] - 1 ) * $args['posts_per_page'], $args['posts_per_page'] );
	}
}
function verify( $condition, $label ) {
	if ( ! $condition ) { fwrite( STDERR, 'FAIL: ' . $label . PHP_EOL ); exit( 1 ); }
	echo 'PASS: ' . $label . PHP_EOL;
}
require dirname( __DIR__ ) . '/wp-claude-bridge.php';
require_once dirname( __DIR__ ) . '/wp-agentra.php';
require dirname( __DIR__ ) . '/wordpress-directory/agentra/agentra.php';
verify( basename( CB_PLUGIN_FILE ) === 'wp-claude-bridge.php', 'legacy basename remains the loaded identity' );
foreach ( cb_oauth_resources() as $key => $resource ) {
	$metadata = cb_oauth_metadata_url( $key );
	$doc = cb_oauth_resource_document( parse_url( $metadata, PHP_URL_PATH ) );
	verify( $doc['resource'] === $resource, 'exact OAuth resource: ' . $key );
}
foreach ( array( 'wp-agentra/v1/mcp', 'claude-bridge/v1/mcp', 'wp-agentra/v1/rpc', 'claude-bridge/v1/sse' ) as $route ) {
	$request = new WP_REST_Request( '/' . $route );
	verify( cb_oauth_challenge( $request ) === 'Bearer resource_metadata="' . cb_oauth_metadata_url( $route ) . '"', 'challenge: ' . $route );
}
$_SERVER['REQUEST_URI'] = '/mcp';
verify( cb_oauth_challenge() === 'Bearer resource_metadata="' . cb_oauth_metadata_url( 'short' ) . '"', 'short challenge' );
$_SERVER['REQUEST_URI'] = '/mcp/';
verify( cb_oauth_challenge() === 'Bearer resource_metadata="' . cb_oauth_metadata_url( 'short-slash' ) . '"', 'short trailing slash' );
verify( cb_oauth_resource_document( '/.well-known/oauth-protected-resource' )['resource'] === rest_url( 'claude-bridge/v1/mcp' ), 'legacy metadata URL' );
verify( null === cb_oauth_resource_document( '/.well-known/oauth-protected-resource/unknown' ), 'unknown metadata rejected' );
$manifest = array( 'slug' => 'wpagentra-connector', 'version' => '3.9.8', 'download_url' => 'https://example.test/wpagentra-connector.zip' );
verify( cb_update_manifest_valid( $manifest, 'wpagentra-connector' ), 'valid Agentra manifest' );
verify( ! cb_update_manifest_valid( $manifest, 'digiwp-ai-bridge' ), 'cross-edition slug rejected' );
$manifest['download_url'] = 'https://example.test/digiwp-ai-bridge.zip';
verify( ! cb_update_manifest_valid( $manifest, 'wpagentra-connector' ), 'cross-edition archive rejected' );
verify( '' === cb_update_slug(), 'standalone is not overwritten by connector' );
$GLOBALS['caps'] = array( 'edit_posts', 'edit_post', 'edit_published_posts' );
$result = agentra_directory_call( 'list_posts', array( 'post_type' => 'post' ) );
verify( 42 === $GLOBALS['query_args']['author'] && count( $result['posts'] ) === 1 && 42 === $result['posts'][0]['id'], 'author is constrained before pagination' );
$GLOBALS['caps'] = array( 'edit_posts', 'edit_post' );
agentra_directory_call( 'list_posts', array( 'post_type' => 'post' ) );
verify( ! in_array( 'publish', $GLOBALS['query_args']['post_status'], true ), 'contributor cannot list published posts' );
$GLOBALS['caps'] = array( 'edit_posts', 'edit_post', 'edit_others_posts', 'edit_published_posts' );
agentra_directory_call( 'list_posts', array( 'post_type' => 'post', 'page' => 2 ) );
verify( ! isset( $GLOBALS['query_args']['author'] ) && 2 === $GLOBALS['query_args']['paged'], 'editor pagination preserved' );
foreach ( array( "\u{0633}", "\u{20AC}", "\u{1F680}" ) as $char ) {
	$text = str_repeat( 'a', 29999 ) . $char;
	$out = agentra_directory_utf8_cut( $text, 30000 );
	verify( $out === str_repeat( 'a', 29999 ) && json_encode( $out ) !== false, 'UTF-8 partial character rejected' );
}
// Preview session: the link's token wins, a cookie carries it on site pages only, exit ends it.
if ( ! function_exists( 'is_admin' ) ) { function is_admin() { return ! empty( $GLOBALS['is_admin'] ); } }
if ( ! function_exists( 'wp_doing_cron' ) ) { function wp_doing_cron() { return false; } }
if ( ! function_exists( 'rest_get_url_prefix' ) ) { function rest_get_url_prefix() { return 'wp-json'; } }
$ok = 'Ab3dEf6hIj9kLm2nOp5q';
verify( cb_preview_token_clean( $ok ) === $ok, 'preview token accepted' );
foreach ( array( 'short', $ok . 'x', 'Ab3dEf6hIj9kLm2nOp5"', array( $ok ), '' ) as $bad ) {
	verify( '' === cb_preview_token_clean( $bad ), 'malformed preview token rejected' );
}
$_SERVER['REQUEST_URI'] = '/shop/';
$_GET = array(); $_COOKIE = array( CB_PREVIEW_COOKIE => $ok );
verify( cb_preview_token() === $ok, 'cookie keeps the preview on later pages' );
$_GET = array( 'cb_preview' => 'Zz3dEf6hIj9kLm2nOp5q' );
verify( cb_preview_token() === 'Zz3dEf6hIj9kLm2nOp5q', 'a new link replaces the session token' );
$_GET = array( 'cb_preview_exit' => '1' );
verify( '' === cb_preview_token(), 'exit request previews nothing' );
$_GET = array();
$GLOBALS['is_admin'] = true;
verify( '' === cb_preview_token(), 'wp-admin never switches theme from the cookie' );
$GLOBALS['is_admin'] = false;
$_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/cart';
verify( '' === cb_preview_token(), 'REST never switches theme from the cookie' );
$_SERVER['REQUEST_URI'] = '/?rest_route=/wp/v2/posts';
verify( '' === cb_preview_token(), 'plain-permalink REST never switches theme' );
$_COOKIE = array();
echo "Agentra regressions passed.\n";
