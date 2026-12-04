<?php

namespace SmartCloud\WPSuite\StaticPublisher;

require_once __DIR__ . '/class-mcp-pro-configuration.php';

final class JobAbilities
{
    public const CATEGORY = 'smartcloud-static-publisher';
    public const SCHEDULE_ABILITY = 'smartcloud-static-publisher/schedule-job';
    public const LIST_TARGETS_ABILITY = 'smartcloud-static-publisher/list-targets';
    public const LIST_CONTENT_SYNC_RULES_ABILITY = 'smartcloud-static-publisher/list-content-sync-rules';
    public const GET_JOB_STATUS_ABILITY = 'smartcloud-static-publisher/get-job-status';
    public const GET_CONFIG_ABILITY = 'smartcloud-static-publisher/get-config';
    public const UPDATE_CONFIG_ABILITY = 'smartcloud-static-publisher/update-config';
    public const READ_PRO_ABILITY = 'smartcloud-static-publisher/read-pro-configuration';
    public const WRITE_PRO_ABILITY = 'smartcloud-static-publisher/save-pro-configuration';
    public const VERIFY_PUBLICATION_ABILITY = 'smartcloud-static-publisher/verify-publication';
    public const ABILITY = self::SCHEDULE_ABILITY;

    public function __construct(private readonly Plugin $plugin, private readonly ?\SmartCloud\WPSuite\StaticPublisher\Admin\Admin $admin = null)
    {
    }

    public function registerHooks(): void
    {
        add_action('wp_abilities_api_categories_init', array($this, 'registerCategory'));
        add_action('wp_abilities_api_init', array($this, 'registerAbilities'), 40);
        add_filter('smartcloud_agent_composer_mcp_ability_names', array($this, 'addComposerAbilities'));
        add_filter('smartcloud_agent_composer_mcp_visible_tools', array($this, 'filterComposerVisibleTools'), 20, 2);
        add_filter('smartcloud_agent_composer_mcp_authorize_tool', array($this, 'authorizeComposerTool'), 20, 4);
        add_filter('smartcloud_agent_composer_mcp_external_ability_capability', array($this, 'composerCapability'), 20, 2);
    }

    public function registerCategory(): void
    {
        if (!function_exists('wp_register_ability_category')) {
            return;
        }
        wp_register_ability_category(self::CATEGORY, array(
            'label' => __('SmartCloud Static Publisher', 'smartcloud-static-publisher'),
            'description' => __('Discover publisher targets and content-sync rules, then queue governed jobs for the external exporter.', 'smartcloud-static-publisher'),
        ));
    }

    public function registerAbilities(): void
    {
        if (!function_exists('wp_register_ability')) {
            return;
        }
        $this->registerScheduleAbility();
        $this->registerTargetDiscoveryAbility();
        $this->registerRuleDiscoveryAbility();
        $this->registerJobStatusAbility();
        $this->registerConfigAbility();
        $this->registerConfigUpdateAbility();
        $this->registerPublicationVerification();
        $this->registerProtectedProRead();
        $this->registerProtectedProWrite();
    }

    private function registerProtectedProRead(): void
    {
        wp_register_ability(self::READ_PRO_ABILITY, array(
            'label' => __('Read publisher targets and schedules', 'smartcloud-static-publisher'),
            'description' => __('Read the connected site’s saved Pro configuration and revision. AWS credential profiles and replacement values are excluded.', 'smartcloud-static-publisher'),
            'category' => self::CATEGORY,
            'input_schema' => array('type' => 'object', 'additionalProperties' => false),
            'output_schema' => array('type' => 'object'),
            'execute_callback' => array($this, 'readProConfiguration'),
            'permission_callback' => array($this, 'canReadConfig'),
            'meta' => array('show_in_rest' => false, 'mcp' => array('public' => false), 'annotations' => array('readonly' => true, 'destructive' => false, 'idempotent' => true)),
        ));
    }

    public function readProConfiguration(array $input = array()): array|\WP_Error
    {
        if (!$this->canReadConfig()) {
            return new \WP_Error('publisher_config_forbidden', __('Publishing configuration access is forbidden.', 'smartcloud-static-publisher'), array('status' => 403));
        }
        $remote = $this->loadProConfiguration();
        if (is_wp_error($remote)) return $remote;
        $revision = $remote['revision'];
        $configuration = $remote['settings'];
        $profiles = array();
        foreach (array_slice((array) ($configuration->deploymentProfiles ?? array()), 0, 50, true) as $name => $profile) {
            if (!is_string($name) || !preg_match('/^[A-Za-z0-9_.-]{1,96}$/D', $name) || !is_object($profile)) continue;
            $origin = is_string($profile->targetOrigin ?? null) ? wp_parse_url($profile->targetOrigin) : null;
            $cache = array();
            foreach (array('htmlCacheControl', 'assetCacheControl') as $key) {
                $value = $profile->s3->{$key} ?? null;
                if (is_string($value) && preg_match('/^[A-Za-z0-9,= _-]{1,128}$/D', $value)) $cache[$key] = $value;
            }
            $profiles[] = array('name' => $name, 'origin' => is_array($origin) && ($origin['scheme'] ?? '') === 'https' &&
                !empty($origin['host']) && !isset($origin['user']) && !isset($origin['pass']) ? 'https://' . $origin['host'] : null,
                'storageConfigured' => !empty($profile->s3->bucket), 'distributionConfigured' => !empty($profile->cloudFront->distributionId),
                'extraReplacementsCount' => count((array) ($profile->extraReplacements ?? array())), 'cache' => $cache);
        }
        $schedules = array();
        foreach (array_slice((array) ($configuration->scheduler->rules ?? array()), 0, 50) as $rule) {
            if (!is_object($rule)) continue;
            $schedules[] = array('id' => sanitize_key((string) ($rule->id ?? '')), 'enabled' => !empty($rule->enabled),
                'type' => sanitize_key((string) ($rule->command ?? $rule->type ?? '')),
                'intervalMinutes' => is_int($rule->intervalMinutes ?? null) ? $rule->intervalMinutes : null,
                'deploymentProfile' => sanitize_text_field((string) ($rule->deploymentProfile ?? '')));
        }
        return array('configured' => $revision > 0, 'revision' => $revision, 'profiles' => $profiles, 'schedules' => $schedules);
    }

    private function loadProConfiguration(): array|\WP_Error
    {
        $error = new \WP_Error('publisher_config_unavailable', __('Publisher Pro configuration is unavailable.', 'smartcloud-static-publisher'), array('status' => 503));
        try {
            $connection = \SmartCloud\WPSuite\Hub\BackendProfiles::settings();
            if ($connection === null && BackendProfile::context() === null) {
                $raw = get_option('smartcloud-wpsuite/site-settings', null) ?? get_option('hub-for-wpsuiteio/site-settings', array());
                $connection = \SmartCloud\WPSuite\Hub\SiteSettings::fromArray(is_object($raw) ? get_object_vars($raw) : (array) $raw);
            }
        } catch (\Throwable) { return $error; }
        if (!$connection || $connection->workspaceApiMode !== 'workspace' || !$connection->siteKey ||
            !$connection->workspaceId || !$connection->siteId || !str_starts_with($connection->platformApiBaseUrl, 'https://')) return $error;
        $relay = defined('WPSUITE_MCP_RELAY') ? WPSUITE_MCP_RELAY : array();
        $site = $connection->workspaceId . '/' . $connection->siteId;
        if ((isset($relay['site']) || !current_user_can('manage_options')) && ($relay['site'] ?? null) !== $site) return $error;
        $endpoint = sprintf('%s/workspace/%s/site/%s/settings?pluginKey=publisher', rtrim($connection->platformApiBaseUrl, '/'),
            rawurlencode($connection->workspaceId), rawurlencode($connection->siteId));
        $response = wp_safe_remote_get($endpoint, array(
            'headers' => array('X-Site-Key' => $connection->siteKey, 'Accept' => 'application/json'),
            'timeout' => 4, 'redirection' => 0, 'limit_response_size' => 262144,
        ));
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) return $error;
        $payload = json_decode(wp_remote_retrieve_body($response));
        if (($payload->site->workspaceId ?? null) !== $connection->workspaceId ||
            ($payload->site->siteId ?? null) !== $connection->siteId || !property_exists($payload, 'configuration')) return $error;
        $config = $payload->configuration;
        if ($config !== null && (($config->workspaceId ?? null) !== $connection->workspaceId ||
            ($config->siteId ?? null) !== $connection->siteId || ($config->pluginKey ?? null) !== 'publisher' ||
            !is_int($config->revision ?? null) || $config->revision < 1 || !($config->settings instanceof \stdClass))) return $error;
        return array('connection' => $connection, 'url' => $endpoint, 'revision' => $config->revision ?? 0,
            'settings' => $config->settings ?? new \stdClass());
    }

    private function registerProtectedProWrite(): void
    {
        wp_register_ability(self::WRITE_PRO_ABILITY, array(
            'label' => __('Save a Publisher profile or draft schedule', 'smartcloud-static-publisher'),
            'description' => __('Create a profile from an existing destination, or save a disabled crawl, publish or content-sync rule. Read the current Pro revision first. WordPress admins activate schedules separately.', 'smartcloud-static-publisher'),
            'category' => self::CATEGORY,
            'input_schema' => McpProConfiguration::schema(),
            'output_schema' => array('type' => 'object'),
            'execute_callback' => array($this, 'saveProConfiguration'),
            'permission_callback' => array($this, 'canWriteConfig'),
            'meta' => array('show_in_rest' => false, 'mcp' => array('public' => false), 'annotations' => array('readonly' => false, 'destructive' => false, 'idempotent' => false)),
        ));
    }

    public function saveProConfiguration(array $input): array|\WP_Error
    {
        if (!$this->canWriteConfig()) {
            return new \WP_Error('publisher_config_forbidden', __('You cannot update publishing configuration.', 'smartcloud-static-publisher'), array('status' => 403));
        }
        $remote = $this->loadProConfiguration();
        if (is_wp_error($remote)) return $remote;
        if (($input['revision'] ?? null) !== $remote['revision']) {
            return new \WP_Error('publisher_config_conflict', __('Read the current Pro configuration before saving.', 'smartcloud-static-publisher'), array('status' => 409));
        }
        $settings = McpProConfiguration::patch($remote['settings'], $input);
        if (is_wp_error($settings)) return $settings;
        $connection = $remote['connection'];
        $response = wp_safe_remote_request($remote['url'], array(
            'method' => 'PUT', 'headers' => array('X-Site-Key' => $connection->siteKey, 'Content-Type' => 'application/json'),
            'body' => wp_json_encode(array('pluginKey' => 'publisher', 'expectedRevision' => $remote['revision'], 'settings' => $settings)),
            'timeout' => 5, 'redirection' => 0, 'limit_response_size' => 262144,
        ));
        $status = is_wp_error($response) ? 0 : wp_remote_retrieve_response_code($response);
        if ($status === 409 || $status === 412) {
            return new \WP_Error('publisher_config_conflict', __('The Pro configuration changed before saving.', 'smartcloud-static-publisher'), array('status' => 409));
        }
        $saved = $status === 200 ? json_decode(wp_remote_retrieve_body($response))->configuration ?? null : null;
        if (($saved->workspaceId ?? null) !== $connection->workspaceId || ($saved->siteId ?? null) !== $connection->siteId ||
            ($saved->pluginKey ?? null) !== 'publisher' || ($saved->revision ?? null) !== $remote['revision'] + 1) {
            return new \WP_Error('publisher_config_unavailable', __('The Pro configuration save could not be verified. Reload before retrying.', 'smartcloud-static-publisher'), array('status' => 503));
        }
        return array('revision' => $saved->revision, 'saved' => isset($input['rule']) ? 'disabled_rule' : 'profile', 'jobStarted' => false);
    }

    private function registerPublicationVerification(): void
    {
        wp_register_ability(self::VERIFY_PUBLICATION_ABILITY, array(
            'label' => __('Check the published origin', 'smartcloud-static-publisher'),
            'description' => __('Check up to five public paths on the saved base target. Returns HTTP status and optional ETag matches. No publishing job is started.', 'smartcloud-static-publisher'),
            'category' => self::CATEGORY,
            'input_schema' => array('type' => 'object', 'additionalProperties' => false, 'required' => array('revision', 'paths'), 'properties' => array(
                'revision' => array('type' => 'string', 'pattern' => '^[a-f0-9]{64}$'),
                'paths' => array('type' => 'array', 'minItems' => 1, 'maxItems' => 5, 'items' => array(
                    'type' => 'object', 'additionalProperties' => false, 'required' => array('path'), 'properties' => array(
                        'path' => array('type' => 'string', 'maxLength' => 200),
                        'expected_etag' => array('type' => 'string', 'maxLength' => 128),
                    ),
                )),
            )),
            'output_schema' => array('type' => 'object'),
            'execute_callback' => array($this, 'verifyPublication'),
            'permission_callback' => array($this, 'canReadConfig'),
            'meta' => array('show_in_rest' => false, 'mcp' => array('public' => false), 'annotations' => array('readonly' => true, 'destructive' => false, 'idempotent' => true)),
        ));
    }

    public function verifyPublication(array $input): array|\WP_Error
    {
        if (!$this->canReadConfig()) {
            return new \WP_Error('publisher_config_forbidden', __('Publishing configuration access is forbidden.', 'smartcloud-static-publisher'), array('status' => 403));
        }
        $saved = $this->getConfig();
        if (($input['revision'] ?? null) !== $saved['revision']) {
            return new \WP_Error('publisher_revision_conflict', __('Read the current publishing configuration first.', 'smartcloud-static-publisher'), array('status' => 409));
        }
        $origin = rtrim($saved['values']['targetOrigin'], '/');
        $url = wp_parse_url($origin);
        if (!is_array($url) || ($url['scheme'] ?? '') !== 'https' || empty($url['host']) || !empty($url['path']) || isset($url['port']) || !wp_http_validate_url($origin)) {
            return new \WP_Error('publisher_origin_invalid', __('The saved base target requires a public HTTPS origin.', 'smartcloud-static-publisher'), array('status' => 422));
        }
        $paths = $input['paths'] ?? null;
        if (!is_array($paths) || !array_is_list($paths) || count($paths) < 1 || count($paths) > 5 || array_diff(array_keys($input), array('revision', 'paths'))) {
            return new \WP_Error('publisher_probe_invalid', __('Supply between one and five verification paths.', 'smartcloud-static-publisher'), array('status' => 400));
        }
        foreach ($paths as $entry) {
            if (!is_array($entry) || !is_string($entry['path'] ?? null) || strlen($entry['path']) > 200 ||
                !preg_match('#^/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]*/?$#D', $entry['path']) ||
                preg_match('#(?:^|/)\.\.?(?:/|$)|//#', $entry['path']) ||
                array_diff(array_keys($entry), array('path', 'expected_etag')) ||
                (isset($entry['expected_etag']) && (!is_string($entry['expected_etag']) || !preg_match('/^(?:W\/)?"[!#-~]{1,120}"$/D', $entry['expected_etag'])))) {
                return new \WP_Error('publisher_probe_invalid', __('Invalid verification path or ETag.', 'smartcloud-static-publisher'), array('status' => 400));
            }
        }
        $results = array();
        foreach ($paths as $entry) {
            $response = wp_safe_remote_head($origin . $entry['path'], array('redirection' => 0, 'timeout' => 1, 'limit_response_size' => 1024));
            $status = is_wp_error($response) ? null : (int) wp_remote_retrieve_response_code($response);
            $etag = is_wp_error($response) ? '' : (string) wp_remote_retrieve_header($response, 'etag');
            $results[] = array('path' => $entry['path'], 'status' => $status,
                'reachable' => $status !== null && $status >= 200 && $status < 300,
                'etag_match' => empty($entry['expected_etag']) || $etag === '' ? null : hash_equals($entry['expected_etag'], $etag));
        }
        return array('target' => 'default', 'revision' => $saved['revision'], 'results' => $results);
    }

    private function registerConfigUpdateAbility(): void
    {
        wp_register_ability(self::UPDATE_CONFIG_ABILITY, array(
            'label' => __('Update Static Publisher configuration', 'smartcloud-static-publisher'),
            'description' => __('Save link format, logging, render navigation timeout or no-JavaScript paths using the revision from get-config. Scheduling a job is a separate operation.', 'smartcloud-static-publisher'),
            'category' => self::CATEGORY,
            'input_schema' => array('type' => 'object', 'additionalProperties' => false, 'required' => array('revision', 'values'), 'properties' => array(
                'revision' => array('type' => 'string', 'pattern' => '^[a-f0-9]{64}$'),
                'values' => self::writableConfigSchema(),
            )),
            'output_schema' => array('type' => 'object', 'additionalProperties' => false, 'required' => array('revision', 'values'), 'properties' => array(
                'revision' => array('type' => 'string'),
                'values' => self::writableConfigSchema(),
            )),
            'execute_callback' => array($this, 'updateConfig'),
            'permission_callback' => array($this, 'canWriteConfig'),
            'meta' => array('show_in_rest' => false, 'mcp' => array('public' => false), 'annotations' => array('readonly' => false, 'destructive' => false, 'idempotent' => false)),
        ));
    }

    public function canWriteConfig(mixed $input = null): bool
    {
        unset($input);
        $actor = $this->composerActor();
        return $this->operationAllowed($actor, 'write') ?? $this->isSiteBuilder($actor);
    }

    public function updateConfig(array $input): array|\WP_Error
    {
        if (!$this->canWriteConfig()) {
            return new \WP_Error('publisher_config_forbidden', __('You cannot update publishing configuration.', 'smartcloud-static-publisher'), array('status' => 403));
        }
        if (array_diff(array_keys($input), array('revision', 'values')) || !is_string($input['revision'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $input['revision']) || !is_array($input['values'] ?? null)
            || !self::validConfigPatch($input['values'])) {
            return new \WP_Error('publisher_config_invalid', __('Supply supported publishing settings and the current revision.', 'smartcloud-static-publisher'), array('status' => 400));
        }
        if ($this->admin === null) {
            return new \WP_Error('publisher_config_unavailable', __('Publishing configuration is unavailable.', 'smartcloud-static-publisher'), array('status' => 503));
        }
        return $this->admin->updateConfigForAbility($input['values'], $input['revision']);
    }

    private static function writableConfigSchema(): array
    {
        return array('type' => 'object', 'additionalProperties' => false, 'minProperties' => 1, 'properties' => array(
            'urlRewriteMode' => array('type' => 'string', 'enum' => array('absolute', 'root-relative', 'relative')),
            'logLevel' => array('type' => 'string', 'enum' => array('error', 'warn', 'info', 'debug')),
            'verbose' => array('type' => 'boolean'),
            'navigationTimeoutMs' => array('type' => 'integer', 'minimum' => 1000, 'maximum' => 120000),
            'noJavaScriptRenderPathPrefixes' => array('type' => 'array', 'maxItems' => 25, 'uniqueItems' => true,
                'items' => array('type' => 'string', 'maxLength' => 160, 'pattern' => '^/[A-Za-z0-9_./~-]+$')),
        ));
    }

    public static function validConfigPatch(array $values): bool
    {
        if ($values === array()) {
            return false;
        }
        foreach ($values as $name => $value) {
            $valid = match ($name) {
                'urlRewriteMode', 'logLevel' => in_array($value, self::writableConfigSchema()['properties'][$name]['enum'], true),
                'verbose' => is_bool($value),
                'navigationTimeoutMs' => is_int($value) && $value >= 1000 && $value <= 120000,
                'noJavaScriptRenderPathPrefixes' => self::validRenderPathPrefixes($value),
                default => false,
            };
            if (!$valid) {
                return false;
            }
        }
        return true;
    }

    private static function validRenderPathPrefixes(mixed $paths): bool
    {
        if (!is_array($paths) || !array_is_list($paths) || count($paths) > 25) {
            return false;
        }
        foreach ($paths as $path) {
            if (!is_string($path) || strlen($path) > 160 || !preg_match('~^/[A-Za-z0-9_./\x7e-]+$~D', $path)
                || str_contains($path, '//') || preg_match('~(?:^|/)\.{1,2}(?:/|$)~D', $path)) {
                return false;
            }
        }
        return count(array_unique($paths)) === count($paths);
    }

    private function registerConfigAbility(): void
    {
        wp_register_ability(self::GET_CONFIG_ABILITY, array(
            'label' => __('Get Static Publisher configuration', 'smartcloud-static-publisher'),
            'description' => __('Read the supported publishing setup fields and its revision. Credentials and advanced settings are excluded.', 'smartcloud-static-publisher'),
            'category' => self::CATEGORY,
            'input_schema' => array('type' => 'object', 'additionalProperties' => false),
            'output_schema' => array('type' => 'object', 'additionalProperties' => false, 'required' => array('revision', 'values'), 'properties' => array(
                'revision' => array('type' => 'string'),
                'values' => array('type' => 'object', 'additionalProperties' => false, 'properties' => array(
                    'targetOrigin' => array('type' => 'string'), 'urlRewriteMode' => array('type' => 'string'),
                    'logLevel' => array('type' => 'string'), 'verbose' => array('type' => 'boolean'), 'navigationTimeoutMs' => array('type' => 'integer'),
                    'noJavaScriptRenderPathPrefixes' => array('type' => 'array', 'items' => array('type' => 'string')),
                    'outputDir' => array('type' => 'string'), 'exporterDir' => array('type' => 'string'),
                    'bucket' => array('type' => 'string'), 'prefix' => array('type' => 'string'), 'region' => array('type' => 'string'),
                )),
            )),
            'execute_callback' => array($this, 'getConfig'),
            'permission_callback' => array($this, 'canReadConfig'),
            'meta' => array('show_in_rest' => false, 'mcp' => array('public' => false), 'annotations' => array('readonly' => true, 'destructive' => false, 'idempotent' => true)),
        ));
    }

    public function getConfig(array $input = array()): array
    {
        unset($input);
        $config = $this->plugin->getConfig();
        $origin = (string) ($config['targetOrigin'] ?? '');
        $parts = wp_parse_url($origin);
        // Never disclose URL credentials, queries or fragments from legacy settings.
        if ($origin !== '.' && (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']))) {
            $origin = '';
        }
        $stored = get_option(BackendProfile::optionName('smartcloud_static_publisher_config'), null);
        return array('revision' => hash_hmac('sha256', (string) wp_json_encode($stored), wp_salt('auth')), 'values' => array(
            'targetOrigin' => $origin,
            'urlRewriteMode' => (string) ($config['urlRewriteMode'] ?? ''),
            'logLevel' => (string) ($config['logLevel'] ?? 'info'),
            'verbose' => !empty($config['verbose']),
            'navigationTimeoutMs' => (int) ($config['navigationTimeoutMs'] ?? 30000),
            'noJavaScriptRenderPathPrefixes' => array_values($config['noJavaScriptRenderPathPrefixes'] ?? array()),
            'outputDir' => (string) ($config['outputDir'] ?? ''),
            'exporterDir' => (string) ($config['exporterDir'] ?? ''),
            'bucket' => (string) ($config['s3']['bucket'] ?? ''),
            'prefix' => (string) ($config['s3']['prefix'] ?? ''),
            'region' => (string) ($config['s3']['region'] ?? ''),
        ));
    }

    public function composerCapability(mixed $capability, string $name): mixed
    {
        if ($this->isConfigAbility($name)) {
            return 'site_build';
        }
        return str_replace('/', '-', $name) === str_replace('/', '-', self::SCHEDULE_ABILITY) && $this->isSiteBuilder($this->composerActor())
            ? 'site_build' : $capability;
    }

    private function isConfigAbility(string $name): bool
    {
        return in_array(self::composerAbilityName($name), array(self::GET_CONFIG_ABILITY, self::UPDATE_CONFIG_ABILITY,
            self::VERIFY_PUBLICATION_ABILITY, self::READ_PRO_ABILITY, self::WRITE_PRO_ABILITY), true);
    }

    private function isSiteBuilder(mixed $actor): bool
    {
        return is_object($actor) && method_exists($actor, 'mode') && method_exists($actor, 'role') && method_exists($actor, 'scopes')
            && (string) $actor->mode() !== 'OPEN' && (string) $actor->role() === 'site-builder'
            && in_array('composer.site.build', (array) $actor->scopes(), true);
    }

    public function canReadConfig(mixed $input = null): bool
    {
        unset($input);
        $actor = $this->composerActor();
        return $this->operationAllowed($actor, 'read') ?? (current_user_can('manage_options') || $this->isSiteBuilder($actor));
    }

    private function operationAllowed(?object $actor, string $operation): ?bool
    {
        return $actor && method_exists($actor, 'allows_operation') ? $actor->allows_operation('static-publisher.' . $operation) : null;
    }

    private function registerScheduleAbility(): void
    {
        wp_register_ability(self::SCHEDULE_ABILITY, array(
            'label' => __('Schedule a Static Publisher job', 'smartcloud-static-publisher'),
            'description' => __('Queues crawl, deploy, publish, or content-sync work and returns a stable job_id plus smartcloud-static-publisher/get-job-status for later progress checks. Never guess a missing target or content-sync rule. If the target is missing or uncertain, explain that smartcloud-static-publisher/list-targets can retrieve the choices and ask whether to call it. For content-sync, content_sync_rule is also required; if it is missing or uncertain, explain that smartcloud-static-publisher/list-content-sync-rules can retrieve the current rules and ask whether to call it. job_type is required only for crawl and publish.', 'smartcloud-static-publisher'),
            'category' => self::CATEGORY,
            'input_schema' => array(
                'type' => 'object',
                'additionalProperties' => false,
                'required' => array('job', 'target'),
                'properties' => array(
                    'job' => array(
                        'type' => 'string',
                        'enum' => array('crawl', 'deploy', 'publish', 'content-sync'),
                        'description' => __('Publisher job to queue.', 'smartcloud-static-publisher'),
                    ),
                    'job_type' => array(
                        'type' => 'string',
                        'enum' => array('full', 'incremental'),
                        'description' => __('Required for crawl and publish; omit for deploy and content-sync.', 'smartcloud-static-publisher'),
                    ),
                    'target' => array(
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 128,
                        'pattern' => '^(default|[A-Za-z0-9._-]+)$',
                        'description' => __('Use a target returned by smartcloud-static-publisher/list-targets. Ask before calling that discovery tool when the requested target is missing or uncertain.', 'smartcloud-static-publisher'),
                    ),
                    'content_sync_rule' => array(
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 256,
                        'description' => __('Required only for content-sync. Use the exact rule_id returned by smartcloud-static-publisher/list-content-sync-rules; ask before calling that discovery tool when the rule is missing or uncertain.', 'smartcloud-static-publisher'),
                    ),
                ),
            ),
            'output_schema' => array(
                'type' => 'object',
                'additionalProperties' => true,
                'required' => array('success', 'job', 'job_id', 'status', 'status_tool', 'queueLength', 'message'),
                'properties' => array(
                    'success' => array('type' => 'boolean'),
                    'job' => array('type' => 'object', 'additionalProperties' => true),
                    'job_id' => array('type' => 'string'),
                    'status' => array('type' => 'string'),
                    'status_tool' => array('type' => 'string'),
                    'queueLength' => array('type' => 'integer', 'minimum' => 0),
                    'coalesced' => array('type' => 'boolean'),
                    'message' => array('type' => 'string'),
                ),
            ),
            'execute_callback' => array($this, 'execute'),
            'permission_callback' => array($this, 'canExecute'),
            'meta' => array(
                'show_in_rest' => false,
                'mcp' => array('public' => false),
                'annotations' => array('readonly' => false, 'destructive' => false, 'idempotent' => false),
            ),
        ));
    }

    private function registerTargetDiscoveryAbility(): void
    {
        wp_register_ability(self::LIST_TARGETS_ABILITY, array(
            'label' => __('List Static Publisher targets', 'smartcloud-static-publisher'),
            'description' => __('Read-only preflight for smartcloud-static-publisher/schedule-job. Returns target values that can be copied verbatim into schedule-job.target. It does not queue work. In protected modes it is Publisher-only; in OPEN mode it is available to every admitted agent.', 'smartcloud-static-publisher'),
            'category' => self::CATEGORY,
            'input_schema' => array('type' => 'object', 'additionalProperties' => false),
            'output_schema' => array(
                'type' => 'object',
                'additionalProperties' => false,
                'required' => array('success', 'evaluated_at', 'targets', 'message'),
                'properties' => array(
                    'success' => array('type' => 'boolean'),
                    'evaluated_at' => array('type' => 'string'),
                    'targets' => array(
                        'type' => 'array',
                        'items' => array(
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => array('target', 'kind', 'resolved_target'),
                            'properties' => array(
                                'target' => array('type' => 'string'),
                                'kind' => array('type' => 'string', 'enum' => array('default', 'profile')),
                                'resolved_target' => array('type' => 'string'),
                            ),
                        ),
                    ),
                    'message' => array('type' => 'string'),
                ),
            ),
            'execute_callback' => array($this, 'listTargets'),
            'permission_callback' => array($this, 'canDiscover'),
            'meta' => array(
                'show_in_rest' => false,
                'mcp' => array('public' => false),
                'annotations' => array('readonly' => true, 'destructive' => false, 'idempotent' => true),
            ),
        ));
    }

    private function registerRuleDiscoveryAbility(): void
    {
        wp_register_ability(self::LIST_CONTENT_SYNC_RULES_ABILITY, array(
            'label' => __('List Static Publisher content-sync rules', 'smartcloud-static-publisher'),
            'description' => __('Read-only preflight for smartcloud-static-publisher/schedule-job with job=content-sync. Returns the exact rule_id and target pairs accepted by the scheduler and indicates whether each rule is currently schedulable. It does not queue work. In protected modes it is Publisher-only; in OPEN mode it is available to every admitted agent.', 'smartcloud-static-publisher'),
            'category' => self::CATEGORY,
            'input_schema' => array(
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => array(
                    'target' => array(
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 128,
                        'pattern' => '^(default|[A-Za-z0-9._-]+)$',
                        'description' => __('Optional schedule-job target filter. Omit it to list rules for every target.', 'smartcloud-static-publisher'),
                    ),
                ),
            ),
            'output_schema' => array(
                'type' => 'object',
                'additionalProperties' => false,
                'required' => array('success', 'evaluated_at', 'rules', 'message'),
                'properties' => array(
                    'success' => array('type' => 'boolean'),
                    'evaluated_at' => array('type' => 'string'),
                    'rules' => array(
                        'type' => 'array',
                        'items' => array(
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => array('rule_id', 'name', 'target', 'effective_target', 'enabled', 'active', 'baseline_status', 'schedulable', 'post_types', 'interval_minutes'),
                            'properties' => array(
                                'rule_id' => array('type' => 'string'),
                                'name' => array('type' => 'string'),
                                'target' => array('type' => 'string'),
                                'effective_target' => array('type' => 'string'),
                                'enabled' => array('type' => 'boolean'),
                                'active' => array('type' => 'boolean'),
                                'baseline_status' => array('type' => 'string', 'enum' => array('ready', 'required', 'missing')),
                                'schedulable' => array('type' => 'boolean'),
                                'post_types' => array('type' => 'array', 'items' => array('type' => 'string')),
                                'interval_minutes' => array('type' => 'integer', 'minimum' => 1),
                            ),
                        ),
                    ),
                    'message' => array('type' => 'string'),
                ),
            ),
            'execute_callback' => array($this, 'listContentSyncRules'),
            'permission_callback' => array($this, 'canDiscover'),
            'meta' => array(
                'show_in_rest' => false,
                'mcp' => array('public' => false),
                'annotations' => array('readonly' => true, 'destructive' => false, 'idempotent' => true),
            ),
        ));
    }

    private function registerJobStatusAbility(): void
    {
        wp_register_ability(self::GET_JOB_STATUS_ABILITY, array(
            'label' => __('Get Static Publisher job status', 'smartcloud-static-publisher'),
            'description' => __('Checks a job previously returned by smartcloud-static-publisher/schedule-job. Use the exact job_id from that response when the user asks whether the job has run. Reports queued jobs with the number of jobs ahead, retry wait, active execution, success, failure with its retained reason, stop/cancellation, timestamps, or an expired/not-found outcome. It never queues or changes work.', 'smartcloud-static-publisher'),
            'category' => self::CATEGORY,
            'input_schema' => array(
                'type' => 'object',
                'additionalProperties' => false,
                'required' => array('job_id'),
                'properties' => array(
                    'job_id' => array(
                        'type' => 'string',
                        'minLength' => 1,
                        'maxLength' => 128,
                        'pattern' => '^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$',
                        'description' => __('Exact job_id returned by schedule-job.', 'smartcloud-static-publisher'),
                    ),
                ),
            ),
            'output_schema' => array(
                'type' => 'object',
                'additionalProperties' => false,
                'required' => array('success', 'found', 'job_id', 'job', 'status', 'terminal', 'jobs_ahead', 'queue_position', 'created_at', 'started_at', 'ended_at', 'next_attempt_at', 'error', 'message'),
                'properties' => array(
                    'success' => array('type' => 'boolean'),
                    'found' => array('type' => 'boolean'),
                    'job_id' => array('type' => 'string'),
                    'job' => array('type' => 'string'),
                    'status' => array('type' => 'string', 'enum' => array('queued', 'retry-wait', 'running', 'success', 'failed', 'stopped', 'cancelled', 'unknown', 'not-found')),
                    'terminal' => array('type' => 'boolean'),
                    'jobs_ahead' => array('type' => 'integer', 'minimum' => 0),
                    'queue_position' => array('type' => 'integer', 'minimum' => 0),
                    'created_at' => array('type' => 'string'),
                    'started_at' => array('type' => 'string'),
                    'ended_at' => array('type' => 'string'),
                    'next_attempt_at' => array('type' => 'string'),
                    'error' => array('type' => 'string'),
                    'message' => array('type' => 'string'),
                ),
            ),
            'execute_callback' => array($this, 'getJobStatus'),
            'permission_callback' => array($this, 'canGetJobStatus'),
            'meta' => array(
                'show_in_rest' => false,
                'mcp' => array('public' => false),
                'annotations' => array('readonly' => true, 'destructive' => false, 'idempotent' => true),
            ),
        ));
    }

    public function execute(array $input): array|\WP_Error
    {
        $job = sanitize_text_field((string) ($input['job'] ?? ''));
        $jobType = sanitize_text_field((string) ($input['job_type'] ?? ''));
        $target = sanitize_text_field((string) ($input['target'] ?? ''));
        $contentSyncRule = sanitize_text_field((string) ($input['content_sync_rule'] ?? ''));
        if (in_array($job, array('crawl', 'publish'), true) && !in_array($jobType, array('full', 'incremental'), true)) {
            return new \WP_Error('publisher_job_type_required', __('job_type must be full or incremental for crawl and publish jobs.', 'smartcloud-static-publisher'), array('status' => 400));
        }
        if (!in_array($job, array('crawl', 'deploy', 'publish', 'content-sync'), true)) {
            return new \WP_Error('invalid_publisher_job', __('job must be crawl, deploy, publish, or content-sync.', 'smartcloud-static-publisher'), array('status' => 400));
        }
        if (in_array($job, array('deploy', 'content-sync'), true) && $jobType !== '') {
            return new \WP_Error('publisher_job_type_not_applicable', __('job_type applies only to crawl and publish jobs.', 'smartcloud-static-publisher'), array('status' => 400));
        }
        if ($job === 'content-sync' && $contentSyncRule === '') {
            return new \WP_Error('content_sync_rule_required', __('content_sync_rule is required for content-sync. Ask whether to call smartcloud-static-publisher/list-content-sync-rules to retrieve the choices.', 'smartcloud-static-publisher'), array('status' => 400));
        }
        if ($job !== 'content-sync' && $contentSyncRule !== '') {
            return new \WP_Error('publisher_content_sync_rule_not_applicable', __('content_sync_rule applies only to content-sync jobs.', 'smartcloud-static-publisher'), array('status' => 400));
        }
        if ($target === '') {
            return new \WP_Error('publisher_target_required', __('target is required. Ask whether to call smartcloud-static-publisher/list-targets to retrieve the choices.', 'smartcloud-static-publisher'), array('status' => 400));
        }
        $deploymentProfile = $target === 'default' ? '' : $this->plugin->sanitizeDeploymentProfileName($target);
        if ($target !== 'default' && $deploymentProfile !== $target) {
            return new \WP_Error('invalid_publisher_target', __('target contains unsupported characters.', 'smartcloud-static-publisher'), array('status' => 400));
        }

        return $this->plugin->enqueueStandardJob(array(
            'command' => $job,
            'crawlMode' => $jobType,
            'deploymentProfile' => $deploymentProfile,
            'contentSyncRuleId' => $contentSyncRule,
        ), 'wp-ability', get_current_user_id());
    }

    public function listTargets(array $input = array()): array|\WP_Error
    {
        unset($input);
        $snapshot = $this->readDiscoverySnapshot('targets');
        if (is_wp_error($snapshot)) {
            return $snapshot;
        }
        $targets = array();
        foreach ((array) $snapshot['targets'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $target = sanitize_text_field((string) ($entry['target'] ?? ''));
            if (
                $target === ''
                || ($target !== 'default' && $this->plugin->sanitizeDeploymentProfileName($target) !== $target)
            ) {
                continue;
            }
            $targets[$target] = array(
                'target' => $target,
                'kind' => $target === 'default' ? 'default' : 'profile',
                'resolved_target' => sanitize_text_field((string) ($entry['resolvedDeploymentProfile'] ?? '')) ?: 'default',
            );
        }
        ksort($targets, SORT_NATURAL | SORT_FLAG_CASE);
        if (isset($targets['default'])) {
            $default = $targets['default'];
            unset($targets['default']);
            $targets = array('default' => $default) + $targets;
        }
        return array(
            'success' => true,
            'evaluated_at' => sanitize_text_field((string) $snapshot['evaluatedAt']),
            'targets' => array_values($targets),
            'message' => __('Copy a target value verbatim into smartcloud-static-publisher/schedule-job.target.', 'smartcloud-static-publisher'),
        );
    }

    public function listContentSyncRules(array $input = array()): array|\WP_Error
    {
        $targetFilter = sanitize_text_field((string) ($input['target'] ?? ''));
        if ($targetFilter !== '' && $targetFilter !== 'default' && $this->plugin->sanitizeDeploymentProfileName($targetFilter) !== $targetFilter) {
            return new \WP_Error('invalid_publisher_target', __('target contains unsupported characters.', 'smartcloud-static-publisher'), array('status' => 400));
        }
        $snapshot = $this->readDiscoverySnapshot('rules');
        if (is_wp_error($snapshot)) {
            return $snapshot;
        }

        $paths = $this->plugin->getRuntimePaths();
        $baselines = $this->plugin->readJsonFile((string) ($paths['contentSyncBaseline'] ?? ''));
        $state = $this->plugin->readJsonFile((string) ($paths['contentSyncState'] ?? ''));
        $baselineEntries = is_array($baselines) && is_array($baselines['entries'] ?? null) ? $baselines['entries'] : array();
        $stateEntries = is_array($state) && is_array($state['rules'] ?? null) ? $state['rules'] : array();
        $activeEntries = array();
        foreach ((array) ($snapshot['entries'] ?? array()) as $entry) {
            if (is_array($entry)) {
                $key = sanitize_text_field((string) ($entry['coalesceKey'] ?? ''));
                if ($key !== '') {
                    $activeEntries[$key] = $entry;
                }
            }
        }
        $identityCounts = array();
        foreach ((array) $snapshot['rules'] as $rule) {
            if (is_array($rule)) {
                $identity = (string) ($rule['ruleId'] ?? '');
                $identityCounts[$identity] = ($identityCounts[$identity] ?? 0) + 1;
            }
        }

        $rules = array();
        foreach ((array) $snapshot['rules'] as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $ruleId = sanitize_text_field((string) ($rule['ruleId'] ?? ''));
            $coalesceKey = sanitize_text_field((string) ($rule['coalesceKey'] ?? ''));
            $target = sanitize_text_field((string) ($rule['target'] ?? '')) ?: 'default';
            if (
                $ruleId === ''
                || $coalesceKey === ''
                || ($target !== 'default' && $this->plugin->sanitizeDeploymentProfileName($target) !== $target)
                || ($targetFilter !== '' && $target !== $targetFilter)
            ) {
                continue;
            }
            $active = !empty($rule['active']);
            $activeEntry = is_array($activeEntries[$coalesceKey] ?? null) ? $activeEntries[$coalesceKey] : array();
            $consumerId = sanitize_text_field((string) ($activeEntry['consumerId'] ?? ''));
            $baseline = is_array($baselineEntries[$coalesceKey] ?? null) ? $baselineEntries[$coalesceKey] : array();
            $ruleState = is_array($stateEntries[$coalesceKey] ?? null) ? $stateEntries[$coalesceKey] : array();
            $identityMatches = $consumerId !== ''
                && ($activeEntry['ruleId'] ?? '') === $ruleId
                && ($baseline['ruleId'] ?? '') === $ruleId
                && ($baseline['coalesceKey'] ?? '') === $coalesceKey
                && ($baseline['consumerId'] ?? '') === $consumerId
                && ($ruleState['ruleId'] ?? '') === $ruleId
                && ($ruleState['coalesceKey'] ?? '') === $coalesceKey
                && ($ruleState['consumerId'] ?? '') === $consumerId;
            $baselineStatus = $identityMatches && ($ruleState['baselineStatus'] ?? '') === 'ready'
                ? 'ready'
                : (($ruleState['baselineStatus'] ?? '') === 'required' ? 'required' : 'missing');
            $unique = ($identityCounts[$ruleId] ?? 0) === 1;
            $postTypes = array_values(array_filter(array_map(
                static fn(mixed $value): string => sanitize_key((string) $value),
                is_array($rule['postTypes'] ?? null) ? $rule['postTypes'] : array()
            )));
            $rules[] = array(
                'rule_id' => $ruleId,
                'name' => $ruleId,
                'target' => $target,
                'effective_target' => sanitize_text_field((string) ($rule['effectiveTarget'] ?? '')) ?: $target,
                'enabled' => !empty($rule['enabled']),
                'active' => $active,
                'baseline_status' => $baselineStatus,
                'schedulable' => $active && $unique && $baselineStatus === 'ready',
                'post_types' => $postTypes,
                'interval_minutes' => max(1, (int) ($rule['intervalMinutes'] ?? 1)),
            );
        }
        usort($rules, static fn(array $left, array $right): int => strcasecmp(
            (string) $left['target'] . '/' . (string) $left['rule_id'],
            (string) $right['target'] . '/' . (string) $right['rule_id']
        ));
        return array(
            'success' => true,
            'evaluated_at' => sanitize_text_field((string) $snapshot['evaluatedAt']),
            'rules' => $rules,
            'message' => __('Choose a schedulable rule and copy rule_id into schedule-job.content_sync_rule with its returned target. Disabled, inactive, duplicate, or non-ready rules cannot be queued.', 'smartcloud-static-publisher'),
        );
    }

    public function getJobStatus(array $input): array|\WP_Error
    {
        $jobId = sanitize_text_field((string) ($input['job_id'] ?? ''));
        if ($jobId === '') {
            return new \WP_Error(
                'publisher_job_id_required',
                __('job_id is required. Use the exact job_id returned by smartcloud-static-publisher/schedule-job.', 'smartcloud-static-publisher'),
                array('status' => 400)
            );
        }
        return $this->plugin->getJobStatus($jobId);
    }

    public function canExecute(mixed $input = null): bool
    {
        if (current_user_can('manage_options')) {
            return true;
        }
        $actor = $this->composerActor();
        if ($actor === null) {
            return false;
        }
        $args = is_array($input) ? $input : array();
        $job = sanitize_text_field((string) ($args['job'] ?? ''));
        $grant = $this->operationAllowed($actor, 'publish');
        if ($grant !== null) {
            return $grant && in_array($job, array('crawl', 'deploy', 'publish', 'content-sync'), true);
        }
        if ((string) $actor->mode() === 'OPEN') {
            return in_array((string) $actor->role(), array('contributor', 'publisher'), true);
        }
        if ($this->isSiteBuilder($actor)) {
            return in_array($job, array('crawl', 'deploy', 'publish', 'content-sync'), true);
        }
        if (in_array($job, array('publish', 'content-sync'), true)) {
            return (string) $actor->role() === 'publisher';
        }
        return in_array((string) $actor->role(), array('contributor', 'publisher'), true);
    }

    public function canDiscover(mixed $input = null): bool
    {
        unset($input);
        if (current_user_can('manage_options')) {
            return true;
        }
        $actor = $this->composerActor();
        if ($actor === null) {
            return false;
        }
        return $this->operationAllowed($actor, 'read') ?? ((string) $actor->mode() === 'OPEN' || (string) $actor->role() === 'publisher' || $this->isSiteBuilder($actor));
    }

    public function canGetJobStatus(mixed $input = null): bool
    {
        if (current_user_can('manage_options')) {
            return true;
        }
        $actor = $this->composerActor();
        if ($actor === null) {
            return false;
        }
        if ((string) $actor->mode() === 'OPEN') {
            return true;
        }
        $jobId = is_array($input) ? sanitize_text_field((string) ($input['job_id'] ?? '')) : '';
        return $this->actorCanReadJobStatus($actor, $jobId);
    }

    public function addComposerAbilities(mixed $names): array
    {
        $abilityNames = is_array($names) ? $names : array();
        array_push($abilityNames, self::SCHEDULE_ABILITY, self::LIST_TARGETS_ABILITY, self::LIST_CONTENT_SYNC_RULES_ABILITY, self::GET_JOB_STATUS_ABILITY, self::GET_CONFIG_ABILITY, self::UPDATE_CONFIG_ABILITY, self::VERIFY_PUBLICATION_ABILITY, self::READ_PRO_ABILITY, self::WRITE_PRO_ABILITY);
        return array_values(array_unique($abilityNames));
    }

    public function authorizeComposerTool(bool $authorized, string $toolName, mixed $args, mixed $actor): bool
    {
        $toolName = self::composerAbilityName($toolName);
        if (is_object($actor) && $this->operationAllowed($actor, 'read') !== null) {
            if ($toolName === self::SCHEDULE_ABILITY) {
                return $authorized && $this->canExecute($args);
            }
            return $authorized;
        }
        if ($this->isConfigAbility($toolName)) {
            return $authorized && $this->isSiteBuilder($actor);
        }
        $publisherAbilities = array(self::SCHEDULE_ABILITY, self::LIST_TARGETS_ABILITY, self::LIST_CONTENT_SYNC_RULES_ABILITY, self::GET_JOB_STATUS_ABILITY);
        if (!$authorized || !in_array($toolName, $publisherAbilities, true)) {
            return $authorized;
        }
        if (!is_object($actor) || !method_exists($actor, 'role') || !method_exists($actor, 'mode')) {
            return false;
        }
        if ((string) $actor->mode() === 'OPEN') {
            return true;
        }
        if (in_array($toolName, array(self::LIST_TARGETS_ABILITY, self::LIST_CONTENT_SYNC_RULES_ABILITY), true)) {
            return (string) $actor->role() === 'publisher' || $this->isSiteBuilder($actor);
        }
        if ($toolName === self::GET_JOB_STATUS_ABILITY) {
            $jobId = is_array($args) ? sanitize_text_field((string) ($args['job_id'] ?? '')) : '';
            return $this->actorCanReadJobStatus($actor, $jobId);
        }
        $input = is_array($args) ? $args : array();
        $job = sanitize_text_field((string) ($input['job'] ?? ''));
        if ($this->isSiteBuilder($actor)) {
            return in_array($job, array('crawl', 'deploy', 'publish', 'content-sync'), true);
        }
        if (in_array($job, array('publish', 'content-sync'), true)) {
            return (string) $actor->role() === 'publisher';
        }
        return in_array((string) $actor->role(), array('contributor', 'publisher'), true);
    }

    public function filterComposerVisibleTools(array $tools, mixed $actor): array
    {
        if (is_object($actor) && $this->operationAllowed($actor, 'read') !== null) {
            return $tools;
        }
        if (
            is_object($actor)
            && method_exists($actor, 'mode')
            && method_exists($actor, 'role')
            && ((string) $actor->mode() === 'OPEN' || (string) $actor->role() === 'publisher' || $this->isSiteBuilder($actor))
        ) {
            return $tools;
        }
        $publisherOnlyAbilities = array(self::LIST_TARGETS_ABILITY, self::LIST_CONTENT_SYNC_RULES_ABILITY);
        $statusAbility = self::GET_JOB_STATUS_ABILITY;
        $actorRole = is_object($actor) && method_exists($actor, 'role') ? (string) $actor->role() : '';
        return array_values(array_filter($tools, static function (mixed $tool) use ($publisherOnlyAbilities, $statusAbility, $actorRole): bool {
            $name = '';
            if (is_object($tool) && method_exists($tool, 'toArray')) {
                $value = $tool->toArray();
                $name = is_array($value) ? (string) ($value['name'] ?? '') : '';
            } elseif (is_object($tool) && method_exists($tool, 'getName')) {
                $name = (string) $tool->getName();
            } elseif (is_array($tool)) {
                $name = (string) ($tool['name'] ?? '');
            }
            $name = self::composerAbilityName($name);
            if (in_array($name, $publisherOnlyAbilities, true)) {
                return false;
            }
            return $name !== $statusAbility || in_array($actorRole, array('contributor', 'publisher'), true);
        }));
    }

    private static function composerAbilityName(string $name): string
    {
        $name = strtolower(str_replace('_', '-', $name));
        $mcpPrefix = self::CATEGORY . '-';
        return str_starts_with($name, $mcpPrefix)
            ? self::CATEGORY . '/' . substr($name, strlen($mcpPrefix))
            : $name;
    }

    private function actorCanReadJobStatus(object $actor, string $jobId): bool
    {
        if ($jobId === '') {
            return false;
        }
        $grant = $this->operationAllowed($actor, 'read');
        if ($grant !== null) {
            return $grant;
        }
        if ($this->isSiteBuilder($actor)) {
            return true;
        }
        $status = $this->plugin->getJobStatus($jobId);
        $job = sanitize_text_field((string) ($status['job'] ?? ''));
        if (in_array($job, array('publish', 'content-sync'), true)) {
            return (string) $actor->role() === 'publisher';
        }
        if (in_array($job, array('crawl', 'deploy'), true)) {
            return in_array((string) $actor->role(), array('contributor', 'publisher'), true);
        }
        return (string) $actor->role() === 'publisher';
    }

    private function composerActor(): ?object
    {
        $actorClass = '\\SmartCloud\\AgentComposer\\Security\\ActorIdentity';
        if (!class_exists($actorClass) || !method_exists($actorClass, 'context')) {
            return null;
        }
        $actor = $actorClass::context();
        return is_object($actor) && method_exists($actor, 'role') && method_exists($actor, 'mode') ? $actor : null;
    }

    private function readDiscoverySnapshot(string $requiredField): array|\WP_Error
    {
        $paths = $this->plugin->getRuntimePaths();
        $snapshot = $this->plugin->readJsonFile((string) ($paths['contentSyncActiveRules'] ?? ''));
        $snapshotHash = $snapshot['identity']['configSha256'] ?? null;
        $configPath = (string) ($paths['config'] ?? '');
        if (
            !is_array($snapshot)
            || (int) ($snapshot['contractVersion'] ?? 0) !== 1
            || empty($snapshot['discoveryReady'])
            || sanitize_text_field((string) ($snapshot['evaluatedAt'] ?? '')) === ''
            || !array_key_exists($requiredField, $snapshot)
            || !is_array($snapshot[$requiredField])
            || ($snapshotHash !== null && (!is_string($snapshotHash) || !is_readable($configPath)
                || hash_file('sha256', $configPath) !== $snapshotHash))
        ) {
            return new \WP_Error(
                'publisher_discovery_snapshot_unavailable',
                __('Publisher discovery data is unavailable. Run or restart the queue runner so it refreshes the target and content-sync rule snapshot, then try again.', 'smartcloud-static-publisher'),
                array('status' => 503)
            );
        }
        return $snapshot;
    }
}
