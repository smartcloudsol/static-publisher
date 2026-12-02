<?php
namespace SmartCloud\WPSuite\StaticPublisher;

if (!defined('ABSPATH')) exit;

/** Preview-bound recovery for an interrupted configuration rebuild. */
final class ConfigRebuildAdmin
{
    private Plugin $plugin;
    public function __construct(Plugin $plugin) { $this->plugin = $plugin; }
    public function registerRoutes(): void
    {
        register_rest_route('smartcloud-static-publisher/v1', '/configuration-rebuild', array(
            array('methods' => 'GET', 'permission_callback' => array($this, 'permission'), 'callback' => array($this, 'preview')),
            array('methods' => 'POST', 'permission_callback' => array($this, 'permission'), 'callback' => array($this, 'execute')),
        ));
    }
    public function permission(\WP_REST_Request $request)
    {
        if (!current_user_can('manage_options') || (is_multisite() && !current_user_can('manage_network_options'))) return new \WP_Error('rebuild_forbidden', __('Configuration rebuild recovery requires administrator access.', 'smartcloud-static-publisher'), array('status' => 403));
        if (!wp_verify_nonce($request->get_header('X-WP-Nonce'), 'wp_rest')) return new \WP_Error('rebuild_nonce', __('Reload this page before restarting the rebuild.', 'smartcloud-static-publisher'), array('status' => 403));
        return true;
    }
    private function response(array $data): \WP_REST_Response { return new \WP_REST_Response($data, 200, array('Cache-Control' => 'no-store')); }
    private function identity(): array
    {
        $p = BackendProfile::context();
        return array('user' => get_current_user_id(), 'blog' => get_current_blog_id(), 'network' => is_multisite() ? get_current_network_id() : 0, 'profile' => $p === null ? null : array_intersect_key($p, array_flip(array('id', 'bindingRevision', 'generation', 'stateNamespace'))));
    }
    /** Reject symbolic links even where their final target would remain within the root. */
    private function safePath(string $path): void
    {
        if ($path === '' || $path[0] !== '/' || strpos($path, "\0") !== false) throw new \RuntimeException('Invalid path');
        $at = '';
        foreach (explode('/', $path) as $part) {
            if ($part === '') continue;
            if ($part === '.' || $part === '..') throw new \RuntimeException('Invalid path');
            $at .= '/' . $part;
            if (is_link($at)) throw new \RuntimeException('Symbolic link');
        }
    }
    private function inspect(): array
    {
        $identity = $this->identity();
        $profile = $identity['profile'];
        $public = $profile === null ? null : array('id' => (string) $profile['id'], 'bindingRevision' => (int) $profile['bindingRevision']);
        $result = array('required' => false, 'canRestart' => false, 'reason' => '', 'profile' => $public);
        if (!$profile || empty($profile['stateNamespace'])) return array($result, null);
        $paths = $this->plugin->getRuntimePaths();
        $runtime = rtrim((string) ($paths['runtime'] ?? ''), '/');
        $this->safePath($runtime);
        if (!str_ends_with($runtime, '/backend-profiles/v2/' . $profile['stateNamespace'] . '/runtime')) throw new \RuntimeException('Invalid runtime');
        if (!is_dir($runtime)) return array($result, null);
        $root = dirname($runtime);
        $config = $this->plugin->getConfig();
        $relative = (string) ($config['outputDir'] ?? '');
        if ($relative === '' || $relative[0] === '/' || strpos($relative, '\\') !== false) throw new \RuntimeException('Invalid output');
        $output = $root . '/' . $relative;
        $this->safePath($output);
        if ($output === $runtime || str_starts_with($output, $runtime . '/') || str_starts_with($runtime, $output . '/')) throw new \RuntimeException('Overlapping output');
        $fence = dirname($output) . '/.' . basename($output) . '-config-rebuild-required.json';
        $this->safePath($fence);
        if (!file_exists($fence)) return array($result, null);
        $result['required'] = true;
        if (!is_file($fence) || !is_readable($fence) || filesize($fence) > 65536) return array($result + array(), null);
        $raw = file_get_contents($fence);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !preg_match('/^[a-f0-9]{64}$/D', (string) ($data['binding'] ?? '')) || !preg_match('/^[a-f0-9]{64}$/D', (string) ($data['config'] ?? '')) || ((array_key_exists('outputVersion', $data) || array_key_exists('outputConfig', $data)) && (($data['outputVersion'] ?? null) !== 2 || !preg_match('/^[a-f0-9]{64}$/D', (string) ($data['outputConfig'] ?? '')))) || ($data['output'] ?? null) !== $output || ($data['runtime'] ?? null) !== $runtime) return array($result, null);
        $state = array('identity' => $identity, 'fence' => hash('sha256', $raw), 'config' => hash('sha256', wp_json_encode($config)), 'runtime' => $runtime, 'output' => $output, 'paths' => $paths, 'settings' => array('maxPages' => $config['maxPages'] ?? 0, 'remoteWorkers' => $config['remoteWorkers'] ?? array()));
        return array($result, $state);
    }
    private function readiness(array $state): string
    {
        $paths = $state['paths'];
        foreach (array('queue', 'currentRun', 'queueRunnerHeartbeat') as $key) $this->safePath((string) ($paths[$key] ?? ''));
        if ((int) $state['settings']['maxPages'] !== 0) return __('Set the page limit to unlimited before restarting the full rebuild.', 'smartcloud-static-publisher');
        foreach (array('render', 'rewrite', 'deploy') as $worker) {
            if (($state['settings']['remoteWorkers'][$worker]['enabled'] ?? false) !== true) return __('Enable all Lambda delegation workers before restarting the full rebuild.', 'smartcloud-static-publisher');
        }
        foreach (array('currentRun', 'queue') as $key) {
            $path = $paths[$key];
            if (file_exists($path)) {
                $raw = is_readable($path) ? file_get_contents($path) : false;
                $decoded = is_string($raw) ? json_decode($raw) : null;
                if (!is_string($raw) || json_last_error() !== JSON_ERROR_NONE || ($key === 'queue' && !is_array($decoded)) || ($key === 'currentRun' && $decoded !== null && !is_object($decoded))) return __('The publishing queue state is unreadable. Resolve it before restarting.', 'smartcloud-static-publisher');
            }
        }
        $current = $this->plugin->readJsonFile($paths['currentRun']);
        if (is_array($current) && !in_array($current['status'] ?? '', array('success', 'failed', 'stopped', 'canceled', 'cancelled'), true)) return __('A publishing job is already active.', 'smartcloud-static-publisher');
        if (count($this->plugin->readQueue()) > 0) return __('The publishing queue is not empty.', 'smartcloud-static-publisher');
        $heartbeat = $this->plugin->readJsonFile($paths['queueRunnerHeartbeat']);
        $checked = is_array($heartbeat) ? strtotime((string) ($heartbeat['checkedAt'] ?? '')) : false;
        if (!$checked || $checked < time() - 300 || $checked > time() + 60 || ($heartbeat['runtimeDir'] ?? null) !== $state['runtime'] || !is_array($heartbeat['capabilities'] ?? null) || !in_array('config-rebuild-restart-v1', $heartbeat['capabilities'], true)) return __('The publishing runner is unavailable or needs an update.', 'smartcloud-static-publisher');
        return '';
    }
    private function locks(array $state): array
    {
        $names = array($state['runtime'] . '/.publishing-operation.lock', dirname($state['output']) . '/.' . basename($state['output']) . '-publishing-operation.lock');
        $locks = array();
        try {
            foreach ($names as $name) {
                $this->safePath($name);
                // Native advisory locks coordinate with the exporter across PHP and Node processes.
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                $handle = fopen($name, 'c');
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the native handle on lock failure.
                if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)) { if ($handle) fclose($handle); throw new \RuntimeException('Operation busy'); }
                $locks[] = $handle;
            }
            return $locks;
        } catch (\Throwable $e) { $this->unlock($locks); throw $e; }
    }
    private function unlock(array $locks): void
    {
        foreach ($locks as $handle) {
            flock($handle, LOCK_UN);
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the native handle after unlocking.
            fclose($handle);
        }
    }
    /** Coordinate queue read/write with the Node runner's exclusive-create lock. */
    private function acquireRunnerQueueLock(array $state): array
    {
        $path = $state['runtime'] . '/queue-mutation.lock';
        $this->safePath($path);
        $token = bin2hex(random_bytes(24));
        // Exclusive creation is the runner's cross-process queue lock protocol.
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        $handle = @fopen($path, 'x');
        if (!$handle) throw new \RuntimeException('Queue busy');
        $stat = fstat($handle);
        $payload = wp_json_encode(array('pid' => getmypid(), 'createdAt' => gmdate('c'), 'token' => $token));
        try {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write to the exclusively created lock inode.
            if (!is_array($stat) || !is_string($payload) || fwrite($handle, $payload) !== strlen($payload) || !fflush($handle)) throw new \RuntimeException('Queue lock failed');
            return array('path' => $path, 'handle' => $handle, 'stat' => $stat, 'payload' => $payload);
        } catch (\Throwable $e) {
            $this->releaseRunnerQueueLock(array('path' => $path, 'handle' => $handle, 'stat' => $stat, 'payload' => $payload));
            throw $e;
        }
    }
    private function releaseRunnerQueueLock(array $lock): void
    {
        $path = $lock['path'];
        clearstatcache(true, $path);
        $current = @lstat($path);
        $owned = is_array($current) && is_array($lock['stat']) && !is_link($path) && $current['dev'] === $lock['stat']['dev'] && $current['ino'] === $lock['stat']['ino'];
        // Only remove the exact lock inode with our unique payload, never a runner's lock.
        if ($owned && is_string($lock['payload']) && @file_get_contents($path) === $lock['payload']) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
            @unlink($path);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the native queue-lock handle.
        fclose($lock['handle']);
    }
    private function token(array $state, int $expiry): string
    {
        unset($state['paths']);
        return $expiry . '.' . hash_hmac('sha256', $expiry . '.' . wp_json_encode($state), wp_salt('nonce'));
    }
    public function preview(\WP_REST_Request $request)
    {
        if (($permission = $this->permission($request)) !== true) return $permission;
        $fallback = array('required' => true, 'canRestart' => false, 'reason' => __('Recovery safety checks could not be completed.', 'smartcloud-static-publisher'), 'profile' => null);
        try {
            list($result, $state) = $this->inspect();
            if (!$result['required']) return $this->response($result);
            $result['reason'] = __('The rebuild marker is invalid or unavailable.', 'smartcloud-static-publisher');
            if (!$state) return $this->response($result);
            $reason = $this->readiness($state);
            if ($reason === '' && file_exists($state['runtime'] . '/queue-mutation.lock')) $reason = __('The publishing queue is busy. Try again shortly.', 'smartcloud-static-publisher');
            if ($reason === '') { try { $locks = $this->locks($state); $this->unlock($locks); } catch (\Throwable $e) { $reason = __('A publishing operation is already active.', 'smartcloud-static-publisher'); } }
            $result['reason'] = $reason;
            if ($reason === '') { $result['canRestart'] = true; $result['confirmationToken'] = $this->token($state, time() + 300); }
            return $this->response($result);
        } catch (\Throwable $e) { return $this->response($fallback); }
    }
    public function execute(\WP_REST_Request $request)
    {
        if (($permission = $this->permission($request)) !== true) return $permission;
        try {
            $input = $request->get_json_params();
            $token = is_array($input) ? ($input['confirmationToken'] ?? '') : '';
            if (($input['confirmed'] ?? null) !== true || !is_string($token) || !preg_match('/^(\d{10})\.[a-f0-9]{64}$/D', $token, $m)) throw new \UnexpectedValueException('Invalid confirmation');
            return $this->plugin->withQueueMutationLock(function () use ($token, $m) {
                list($result, $state) = $this->inspect();
                $expires = (int) $m[1];
                if (!$result['required'] || !$state || $expires < time() || $expires > time() + 300 || !hash_equals($this->token($state, $expires), $token)) throw new \UnexpectedValueException('Changed confirmation');
                $queueLock = $this->acquireRunnerQueueLock($state);
                try {
                    list($latest, $state) = $this->inspect();
                    if (!$latest['required'] || !$state || !hash_equals($this->token($state, $expires), $token)) throw new \UnexpectedValueException('Changed confirmation');
                    if ($this->readiness($state) !== '') throw new \UnexpectedValueException('Queue changed');
                    $locks = $this->locks($state);
                    try { return $this->plugin->enqueueStandardJob(array('command' => 'publish', 'crawlMode' => 'full'), 'wp-admin-rebuild-recovery', null, $state['fence']); }
                    finally { $this->unlock($locks); }
                } finally { $this->releaseRunnerQueueLock($queueLock); }
            });
        } catch (\Throwable $e) { return new \WP_Error('rebuild_unavailable', __('The rebuild could not be restarted. Review its current status and try again.', 'smartcloud-static-publisher'), array('status' => 409)); }
    }
}
