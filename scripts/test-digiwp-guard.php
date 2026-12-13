<?php
// Guard regression checks without bootstrapping a live WordPress installation.
$root = sys_get_temp_dir() . '/digiwp-guard-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
$root = realpath($root);
define('ABSPATH', $root . '/');
define('WP_CONTENT_DIR', $root . '/wp-content');
define('CB_PLUGIN_FILE', __FILE__);
$GLOBALS['opts'] = [];
function add_action(...$a) {}
function add_filter(...$a) {}
function add_option($k,$v,...$a) { if(array_key_exists($k,$GLOBALS['opts']))return false; $GLOBALS['opts'][$k]=$v;return true; }
function get_option($k,$d=false) { return $GLOBALS['opts'][$k] ?? $d; }
function update_option($k,$v,...$a) { $GLOBALS['opts'][$k]=$v;return true; }
function delete_option($k) { unset($GLOBALS['opts'][$k]);return true; }
function check($v,$label) { if(!$v){fwrite(STDERR,"FAIL: $label\n");exit(1);} echo "PASS: $label\n"; }
// Load the exact Guard implementation, not a rewritten detector.
$source=file_get_contents(dirname(__DIR__).'/wp-agentra.php');
$start=strpos($source,'function cb_guard_stub()');
$end=strpos($source,'function cb_op_security_scan(', $start);
check($start!==false && $end!==false,'Guard implementation exists');
eval(substr($source,$start,$end-$start));
$sample="<?php\nif (false) { eval(base64_decode('')); }\n";
$comment="<?php\n// eval(base64_decode(''))\necho 'test';";
check(cb_guard_classify('events.php',$sample)['auto']===true,'packed isolated executable');
check(empty(cb_guard_classify('events.php',$comment)['auto']),'comments do not trigger containment');
check(cb_guard_classify('wp-admin/index.php',$sample,false)===null,'manifest-known file not heuristically quarantined');
check(cb_guard_classify('events.php',cb_guard_stub())===null,'quarantine stub ignored');
check(count(cb_guard_known_hashes())===7,'seven verified incident fingerprints');
check(cb_guard_robots_warning("User-agent: *\nSitemap: https://example.test/sitemap12.xml\nSitemap: https://example.test/sitemap34.xml")!==null,'numbered sitemap spam');
check(cb_guard_robots_warning("Sitemap: https://example.test/wp-sitemap.xml")===null,'standard sitemap preserved');
$path=$root.'/events.php';file_put_contents($path,$sample);
$hit=array_merge(cb_guard_classify('events.php',$sample),['path'=>'events.php','sha256'=>hash('sha256',$sample)]);
check(cb_guard_contain($hit)==='blocked_403','atomic quarantine');
check(file_get_contents($path)===cb_guard_stub(),'malware replaced by inert stub');
check(get_option('cb_guard_evidence_'.$hit['sha256'])===base64_encode($sample),'exact evidence retained');
check(cb_guard_contain($hit)==='changed_since_scan','changed content never overwritten');
file_put_contents($root.'/other.php',$sample);symlink($root.'/other.php',$root.'/link.php');
$hit['path']='link.php';check(cb_guard_contain($hit)==='path_changed','symlink refused');
check(file_get_contents($root.'/other.php')===$sample,'symlink target preserved');
$hit['path']='../escape.php';check(cb_guard_contain($hit)==='invalid_path','traversal refused');
unlink($root.'/link.php');unlink($root.'/other.php');unlink($path);rmdir($root);
echo "Guard regression checks passed.\n";

