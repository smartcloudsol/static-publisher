<?php
namespace {
    define('ABSPATH', __DIR__);
    class WP_Error { public function __construct(public $code, public $message, public $data = null) {} }
    class WP_REST_Request { public function __construct(public $body = array(), public $nonce = 'ok') {} public function get_header($x) { return $this->nonce; } public function get_json_params() { return $this->body; } }
    class WP_REST_Response { public function __construct(public $data, public $status, public $headers) {} }
    function __($s, $domain = '') { return $s; }
    function current_user_can($cap) { return $GLOBALS['allowed']; }
    function is_multisite() { return false; }
    function wp_verify_nonce($nonce, $action) { return $nonce === 'ok'; }
    function get_current_user_id() { return 1; }
    function get_current_blog_id() { return 1; }
    function wp_json_encode($v) { return json_encode($v); }
    function wp_salt($x) { return 'test-secret'; }
}
namespace SmartCloud\WPSuite\StaticPublisher {
    class BackendProfile { public static $profile = array('id'=>'development', 'bindingRevision'=>1, 'generation'=>1, 'stateNamespace'=>'development/bindings/1'); public static function context() { return self::$profile; } }
    class Plugin {
        public $throwEnqueue = false; public $nodeBlocked = false; public $queue = array(); public $current = null; public $job = null; public $config = array('outputDir'=>'export', 'maxPages'=>0, 'remoteWorkers'=>array('render'=>array('enabled'=>true), 'rewrite'=>array('enabled'=>true), 'deploy'=>array('enabled'=>true)));
        public function __construct(public $root) {}
        public function getConfig() { return $this->config; }
        public function getRuntimePaths() { $r = $this->root . '/runtime'; return array('runtime'=>$r, 'queue'=>$r.'/queue.json', 'currentRun'=>$r.'/current.json', 'queueRunnerHeartbeat'=>$r.'/heartbeat.json'); }
        public function readJsonFile($p) { if (str_ends_with($p, '/current.json')) return $this->current; return is_file($p) ? json_decode(file_get_contents($p), true) : null; }
        public function readQueue() { return $this->queue; }
        public function withQueueMutationLock($f) { return $f(); }
        public function enqueueStandardJob($data, $source, $user, $hash) { $node = @fopen($this->root.'/runtime/queue-mutation.lock', 'x'); $this->nodeBlocked = $node === false; if ($node) fclose($node); if ($this->throwEnqueue) throw new \RuntimeException('enqueue failure'); $this->job = array($data, $source, $user, $hash); $this->queue[] = $this->job; return array('queued'=>true); }
    }
    require __DIR__ . '/../includes/class-config-rebuild-admin.php';
    function check($ok, $what) { if (!$ok) throw new \RuntimeException($what); }
    $GLOBALS['allowed'] = true;
    $base = sys_get_temp_dir() . '/wpsuite-rebuild-' . bin2hex(random_bytes(5)); $root = $base . '/backend-profiles/v2/development/bindings/1'; mkdir($root, 0777, true); mkdir($root.'/runtime'); mkdir($root.'/export');
    $p = new Plugin($root); $admin = new ConfigRebuildAdmin($p); $req = new \WP_REST_Request();
    check($admin->preview($req)->data['required'] === false, 'no marker');
    $savedProfile = BackendProfile::$profile; BackendProfile::$profile = null; check($admin->preview($req)->data['required'] === false, 'ordinary profile'); BackendProfile::$profile = array('id'=>'development', 'bindingRevision'=>1); check($admin->preview($req)->data['required'] === false, 'legacy profile'); BackendProfile::$profile = $savedProfile;
    rename($root.'/runtime', $root.'/runtime-missing'); check($admin->preview($req)->data['required'] === false, 'missing runtime'); rename($root.'/runtime-missing', $root.'/runtime');
    $GLOBALS['allowed'] = false; check($admin->preview($req) instanceof \WP_Error, 'permission'); $GLOBALS['allowed'] = true;
    check($admin->preview(new \WP_REST_Request(array(), 'bad')) instanceof \WP_Error, 'nonce');
    $fence = $root.'/.export-config-rebuild-required.json'; file_put_contents($fence, '{}');
    check(!$admin->preview($req)->data['canRestart'], 'malformed');
    $data = array('binding'=>str_repeat('a',64), 'config'=>str_repeat('b',64), 'outputVersion'=>2, 'outputConfig'=>str_repeat('c',64), 'output'=>$root.'/export', 'runtime'=>$root.'/runtime');
    file_put_contents($fence, json_encode($data));
    check(!$admin->preview($req)->data['canRestart'], 'old runner');
    file_put_contents($root.'/runtime/heartbeat.json', json_encode(array('checkedAt'=>gmdate('c'), 'runtimeDir'=>$root.'/runtime', 'capabilities'=>array('config-rebuild-restart-v1'))));
    $preview = $admin->preview($req)->data; check($preview['canRestart'], 'ready');
    $heartbeat = $root.'/runtime/heartbeat.json'; file_put_contents($heartbeat, json_encode(array('checkedAt'=>gmdate('c'), 'runtimeDir'=>'/another/profile/runtime', 'capabilities'=>array('config-rebuild-restart-v1')))); check(!$admin->preview($req)->data['canRestart'], 'wrong heartbeat runtime'); file_put_contents($heartbeat, json_encode(array('checkedAt'=>gmdate('c'), 'runtimeDir'=>$root.'/runtime', 'capabilities'=>array('config-rebuild-restart-v1'))));
    file_put_contents($root.'/runtime/queue.json', '{'); check(!$admin->preview($req)->data['canRestart'], 'invalid queue'); unlink($root.'/runtime/queue.json'); file_put_contents($root.'/runtime/current.json', '{'); check(!$admin->preview($req)->data['canRestart'], 'invalid current'); unlink($root.'/runtime/current.json');
    $p->config['maxPages'] = 1; check(!$admin->preview($req)->data['canRestart'], 'limited'); $p->config['maxPages'] = 0; $p->config['remoteWorkers']['render']['enabled'] = false; check(!$admin->preview($req)->data['canRestart'], 'delegation disabled'); $p->config['remoteWorkers']['render']['enabled'] = true;
    $p->current = array('status'=>'running'); check(!$admin->preview($req)->data['canRestart'], 'active'); $p->current = null;
    $p->queue = array(array('id'=>'x')); check(!$admin->preview($req)->data['canRestart'], 'queue'); $p->queue = array();
    $lock = fopen($root.'/runtime/.publishing-operation.lock', 'c'); flock($lock, LOCK_EX); check(!$admin->preview($req)->data['canRestart'], 'locked'); flock($lock, LOCK_UN); fclose($lock);
    $p->config['other'] = 'changed'; check($admin->execute(new \WP_REST_Request(array('confirmed'=>true,'confirmationToken'=>$preview['confirmationToken']))) instanceof \WP_Error, 'stale config'); unset($p->config['other']);
    $preview = $admin->preview($req)->data; file_put_contents($fence, json_encode($data).' '); check($admin->execute(new \WP_REST_Request(array('confirmed'=>true,'confirmationToken'=>$preview['confirmationToken']))) instanceof \WP_Error, 'stale fence');
    $preview = $admin->preview($req)->data; $queueLock = $root.'/runtime/queue-mutation.lock'; file_put_contents($queueLock, 'node-owned'); check(!$admin->preview($req)->data['canRestart'], 'existing node lock blocks preview'); check($admin->execute(new \WP_REST_Request(array('confirmed'=>true,'confirmationToken'=>$preview['confirmationToken']))) instanceof \WP_Error && file_get_contents($queueLock) === 'node-owned', 'existing node lock preserved'); unlink($queueLock);
    $p->throwEnqueue = true; check($admin->execute(new \WP_REST_Request(array('confirmed'=>true,'confirmationToken'=>$preview['confirmationToken']))) instanceof \WP_Error && !file_exists($queueLock) && $p->nodeBlocked, 'lock held and released on exception'); $p->throwEnqueue = false;
    $preview = $admin->preview($req)->data; $result = $admin->execute(new \WP_REST_Request(array('confirmed'=>true,'confirmationToken'=>$preview['confirmationToken']))); check(($result['queued'] ?? false) && $p->job[3] === hash_file('sha256', $fence) && $p->job[0]['crawlMode'] === 'full' && $p->nodeBlocked && !file_exists($queueLock), 'valid enqueue');
    check($admin->execute(new \WP_REST_Request(array('confirmed'=>true,'confirmationToken'=>$preview['confirmationToken']))) instanceof \WP_Error, 'double enqueue');
    unlink($fence); symlink($root.'/runtime/heartbeat.json', $fence); check(!$admin->preview($req)->data['canRestart'], 'symlink'); unlink($fence);
    foreach (glob($root.'/runtime/*') as $f) unlink($f); foreach (glob($root.'/runtime/.*') as $f) if (!in_array(basename($f), array('.', '..'), true)) unlink($f); rmdir($root.'/runtime'); rmdir($root.'/export'); unlink($root.'/.export-publishing-operation.lock'); rmdir($root); rmdir(dirname($root)); rmdir(dirname($root, 2)); rmdir(dirname($root, 3)); rmdir(dirname($root, 4)); rmdir(dirname($root, 5));
    echo "config rebuild admin: PASS\n";
}
