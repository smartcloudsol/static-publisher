<?php
declare(strict_types=1);
function sanitize_text_field(string $value): string { return trim($value); }
function sanitize_key(string $value): string { return $value; }
function __(string $value, string $domain = ''): string { return $value; }
function wp_mkdir_p(string $path): bool { return true; }
function wp_generate_uuid4(): string { return 'fixture-id'; }
function get_current_user_id(): int { return 1; }
function is_wp_error(mixed $value): bool { return $value instanceof WP_Error; }
class WP_Error { public function __construct(public string $code, public string $message, public array $data) {} }
class BackendProfile { public static $profile = ['id'=>'development', 'bindingRevision'=>1, 'stateNamespace'=>'development/bindings/1']; public static function context() { return self::$profile; } public static function assertTarget(array $config): void {} public static function assertRunnerReady(): void {} public static function writeCurrentBindings(): void {} }

$source = file_get_contents(dirname(__DIR__) . '/smartcloud-static-publisher.php');
$start = strpos($source, '    private function enqueueStandardJobLocked(');
$end = strpos($source, '    public function ', $start);
if ($start === false || $end === false) throw new RuntimeException('Could not extract enqueue method');
$method = str_replace('private function enqueueStandardJobLocked', 'public function enqueueStandardJobLocked', substr($source, $start, $end - $start));
eval('class EnqueueFixture { public array $queue = []; public array $config = ["maxPages"=>0, "remoteWorkers"=>["render"=>["enabled"=>true], "rewrite"=>["enabled"=>true], "deploy"=>["enabled"=>true]]]; ' . $method . '
 public function getRuntimePaths() { return ["runtime" => "/tmp", "config" => "config", "queue" => "queue", "currentRun" => "current"]; }
 public function getConfig() { return $this->config; } public function buildRuntimeConfig($config) { return $config; } public function persistRuntimeConfig($config) { return ["backendProfile"=>BackendProfile::context(), "marker"=>"snapshot"]; }
 public function writeJsonFile($path, $value) { if ($path === "queue") $this->queue = $value; }
 public function readQueue() { return $this->queue; } public function withQueueMutationLock($callback) { return $callback(); }
 public function getWpSuiteRuntimeConfig() { return []; } public function appendAuditLogEntry($entry) {}
 public function sanitizeJobForState($job) { return $job; } public function sanitizeDeploymentProfileName($value) { return $value; }
}');
function expect(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
$hash = str_repeat('a', 64);
$full = ['command'=>'publish', 'crawlMode'=>'full'];
$fixture = new EnqueueFixture();
$result = $fixture->enqueueStandardJobLocked($full, 'wp-admin-rebuild-recovery', 1, $hash);
expect(is_array($result) && count($fixture->queue) === 1, 'Valid restart queues');
$job = $fixture->queue[0];
expect($job['restartConfigRebuild'] === $hash && $job['backendProfile'] === BackendProfile::$profile && $job['runtimeConfigSnapshot']['marker'] === 'snapshot', 'Job retains fence and profile snapshot');
foreach ([['data'=>$full + ['restartConfigRebuild'=>$hash], 'hash'=>null], ['data'=>$full, 'hash'=>'bad'], ['data'=>['command'=>'publish'], 'hash'=>$hash], ['data'=>['command'=>'publish','crawlMode'=>'incremental'], 'hash'=>$hash], ['data'=>['command'=>'crawl','crawlMode'=>'full'], 'hash'=>$hash]] as $case) {
    $fixture = new EnqueueFixture(); $result = $fixture->enqueueStandardJobLocked($case['data'], 'wp-admin', 1, $case['hash']);
    expect($result instanceof WP_Error && !$fixture->queue, 'Invalid restart rejected before queue');
}
$profile = BackendProfile::$profile;
foreach ([null, ['id'=>'development']] as $invalidProfile) {
    BackendProfile::$profile = $invalidProfile; $fixture = new EnqueueFixture();
    expect($fixture->enqueueStandardJobLocked($full, 'wp-admin', 1, $hash) instanceof WP_Error && !$fixture->queue, 'Missing binding rejected');
}
BackendProfile::$profile = $profile;
$fixture = new EnqueueFixture(); $fixture->config['maxPages'] = 1;
expect($fixture->enqueueStandardJobLocked($full, 'wp-admin', 1, $hash) instanceof WP_Error && !$fixture->queue, 'Page cap rejected');
foreach (['render','rewrite','deploy'] as $worker) {
    $fixture = new EnqueueFixture(); $fixture->config['remoteWorkers'][$worker]['enabled'] = false;
    expect($fixture->enqueueStandardJobLocked($full, 'wp-admin', 1, $hash) instanceof WP_Error && !$fixture->queue, 'Missing worker rejected');
}
define('ABSPATH', __DIR__ . '/'); define('SMARTCLOUD_STATIC_PUBLISHER_BOOTSTRAPPED', true);
require dirname(__DIR__) . '/smartcloud-static-publisher.php';
$plugin = (new ReflectionClass(\SmartCloud\WPSuite\StaticPublisher\Plugin::class))->newInstanceWithoutConstructor();
foreach (['buildManualJobCommandPosix', 'buildManualJobCommandPowerShell'] as $name) {
    $method = new ReflectionMethod($plugin, $name);
    $cmd = $method->invoke($plugin, $full + ['restartConfigRebuild'=>$hash]);
    expect(str_contains($cmd, '--restart-config-rebuild') && str_contains($cmd, $hash), 'Valid flag forwarded by ' . $name);
    foreach ([['command'=>'crawl','crawlMode'=>'full'], ['command'=>'publish','crawlMode'=>'incremental'], ['command'=>'deploy']] as $other) {
        expect(!str_contains($method->invoke($plugin, $other + ['restartConfigRebuild'=>$hash]), '--restart-config-rebuild'), 'Flag omitted for other commands');
    }
    expect(!str_contains($method->invoke($plugin, $full + ['restartConfigRebuild'=>'bad']), '--restart-config-rebuild'), 'Invalid flag omitted');
}
echo "Queue configuration rebuild tests passed.\n";
