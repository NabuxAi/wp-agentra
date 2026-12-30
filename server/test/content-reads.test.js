import test from 'node:test'
import assert from 'node:assert/strict'
import { spawnSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import { classify, offeredTools } from '../src/authority.js'
import { CONTENT_READS } from '../src/tool-input.js'

test('only post and page getters and lists become reads, each offered once', () => {
  for (const name of CONTENT_READS) {
    assert.equal(classify(name), 'read')
    assert.equal(offeredTools('yolo').filter(item => item === name).length, 1)
  }
  for (const name of ['get_users', 'list_orders', 'delete_posts', 'update_pages', 'get_unknown']) {
    assert.equal(classify(name), 'sensitive')
  }
})

const hasPhp = spawnSync('php', ['-v']).status === 0
const harness = String.raw`class WP_Error { function __construct( $code, $message ) {} }
function cb_op_wp_rest( $args ) { return $args; }
function cb_job_types() { return array(); }
function cb_skill_list() { return array(); }
function check( $ok, $name ) { if ( ! $ok ) { throw new Exception( $name ); } }
$src = file_get_contents( $argv[1] );
foreach ( array( 'cb_tools', 'cb_run_rest_tool', 'cb_rest_resources' ) as $fn ) {
    $start = strpos( $src, 'function ' . $fn . '(' );
    eval( substr( $src, $start, strpos( $src, "\n}", $start ) + 2 - $start ) );
}
$tools = array_column( cb_tools(), null, 'name' );
foreach ( array( 'pages', 'posts' ) as $type ) {
    $tool = $tools['get_' . $type];
    $route = '/wp/v2/' . $type;
    check( empty( $tool['inputSchema']['required'] ), 'optional id' );
    $filters = array( 'search' => 'sample', 'per_page' => 2 );
    check( cb_run_rest_tool( $tool['rest'], $filters ) === array( 'method' => 'GET', 'route' => $route, 'params' => $filters ), 'filtered list' );
    check( cb_run_rest_tool( $tool['rest'], array( 'id' => 42 ) ) === array( 'method' => 'GET', 'route' => $route . '/42' ), 'single item' );
    foreach ( array( 0, -1, null, false, '1/path', array( 3 ) ) as $id ) {
        check( cb_run_rest_tool( $tool['rest'], array( 'id' => $id ) ) instanceof WP_Error, 'invalid id' );
    }
}
foreach ( array( 'update_pages', 'delete_posts', 'get_users' ) as $name ) {
    check( cb_run_rest_tool( $tools[$name]['rest'], array() ) instanceof WP_Error, $name );
    check( in_array( 'id', $tools[$name]['inputSchema']['required'], true ), $name . ' schema' );
}
`

for (const file of ['wp-agentra.php', 'dist/digiwp-ai-bridge/digiwp-ai-bridge.php', 'dist/wpagentra-connector/wpagentra-connector.php']) {
  test(file + ' routes filtered lists and individual items correctly', { skip: !hasPhp }, () => {
    const path = fileURLToPath(new URL('../../' + file, import.meta.url))
    const run = spawnSync('php', ['-r', harness, path], { encoding: 'utf8' })
    assert.equal(run.status, 0, run.stderr || run.stdout)
  })
}
