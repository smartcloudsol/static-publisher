<?php

namespace SmartCloud\WPSuite\StaticPublisher\Admin;

require_once dirname(__DIR__, basename(__DIR__) === 'php' ? 2 : 1) . '/includes/class-backend-profile.php';

use SmartCloud\WPSuite\StaticPublisher\Plugin;
use SmartCloud\WPSuite\StaticPublisher\ContentChangeJournal;
use WP_REST_Request;
use WP_REST_Response;
use const SmartCloud\WPSuite\StaticPublisher\VERSION;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/surface.php';
require_once __DIR__ . '/configuration-reset.php';

class Admin
{
    use PublishingSurface;
    use PublishingConfigurationReset;
    private const SLUG = 'smartcloud-static-publisher';
    private const MENU_SLUG = 'smartcloud-static-publisher';
    private const OPTION_KEY = 'smartcloud_static_publisher_config';
    private const REST_NAMESPACE = 'smartcloud-static-publisher/v1';

    private Plugin $plugin;
    private string $adminPageHook = '';
    private bool $assetsEnqueued = false;

    public function __construct(Plugin $plugin)
    {
        $this->plugin = $plugin;
    }

    public function registerHooks(): void
    {
        add_filter('smartcloud_wpsuite_admin_capabilities', array($this, 'registerHubCapabilities'));
        add_filter('smartcloud_wpsuite_deployment_candidate_adapters', array($this, 'registerDeploymentCandidate'));
        add_action('admin_menu', array($this, 'addMenu'), 30);
        add_action('admin_enqueue_scripts', array($this, 'enqueueAssets'));
        add_action('rest_api_init', array($this, 'registerRestRoutes'));
    }

    /** Register navigation without depending on a particular hub generation. */
    public function registerHubCapabilities(array $capabilities): array
    {
        $capabilities[] = array(
            'schema_version' => 1,
            'id' => 'static-publishing',
            'product_id' => 'smartcloud-static-publisher',
            'label' => __('Static Publishing', 'smartcloud-static-publisher'),
            'product' => __('Static Publisher', 'smartcloud-static-publisher'),
            'description' => __('Keep WordPress as the CMS and publish a static frontend.', 'smartcloud-static-publisher'),
            'order' => 60,
            'primary_url' => admin_url('admin.php?page=' . self::MENU_SLUG),
            'primary_label' => __('Open Static Publishing', 'smartcloud-static-publisher'),
            'required_capability' => 'manage_options',
            'detail_page' => self::MENU_SLUG,
            'detail_enqueue' => array($this, 'enqueueProductDetails'),
            'surface_extension' => 'static-publishing',
            'surface_enqueue' => array($this, 'enqueueProductDetails'),
            'configuration_reset' => $this->publishingConfigurationReset(),
            'surface_provider' => array($this, 'publishingSurface'),
            'surface_save' => array($this, 'savePublishingSurface'),
            'surface_action' => array($this, 'publishingSurfaceAction'),
            'advanced_links' => array(
                array('label' => __('Content journal cleanup', 'smartcloud-static-publisher'), 'url' => admin_url('admin.php?page=' . self::MENU_SLUG . '&section=maintenance'), 'required_capability' => 'manage_options'),
                array('label' => __('Publishing jobs and logs', 'smartcloud-static-publisher'), 'url' => admin_url('admin.php?page=' . self::MENU_SLUG . '&section=jobs'), 'required_capability' => 'manage_options'),
                array('label' => __('Publisher configuration', 'smartcloud-static-publisher'), 'url' => admin_url('admin.php?page=' . self::MENU_SLUG . '&section=configuration'), 'required_capability' => 'manage_options'),
                array('label' => __('Publishing audit', 'smartcloud-static-publisher'), 'url' => admin_url('admin.php?page=' . self::MENU_SLUG . '&section=audit'), 'required_capability' => 'manage_options'),
                array('label' => __('Publishing schedule', 'smartcloud-static-publisher'), 'url' => admin_url('admin.php?page=' . self::MENU_SLUG . '&section=scheduler'), 'required_capability' => 'manage_options'),
                array('label' => __('Additional deployment targets', 'smartcloud-static-publisher'), 'url' => admin_url('admin.php?page=' . self::MENU_SLUG . '&section=extraTargets'), 'required_capability' => 'manage_options'),
                array('label' => __('Static Publisher Settings', 'smartcloud-static-publisher'), 'url' => admin_url('admin.php?page=' . self::MENU_SLUG), 'required_capability' => 'manage_options'),
            ),
            'quick_links' => array(
            ),
            'legacy_menu_slugs' => array(self::MENU_SLUG),
        );
        return $capabilities;
    }

    public function addMenu(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $parentSlug = defined('SMARTCLOUD_WPSUITE_CANONICAL_SLUG') ? SMARTCLOUD_WPSUITE_CANONICAL_SLUG : 'smartcloud-wpsuite';
        if (menu_page_url($parentSlug, false) === '') {
            add_menu_page(
                __('SmartCloud', 'smartcloud-static-publisher'),
                __('SmartCloud', 'smartcloud-static-publisher'),
                'manage_options',
                $parentSlug,
                '__return_null',
                'dashicons-cloud',
                56
            );
        }

        $this->adminPageHook = (string) add_submenu_page(
            $parentSlug,
            __('Static Publisher', 'smartcloud-static-publisher'),
            __('Static Publisher', 'smartcloud-static-publisher'),
            'manage_options',
            self::MENU_SLUG,
            array($this, 'renderPage')
        );
    }

    public function renderPage(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to access this page.', 'smartcloud-static-publisher'));
        }

        echo '<div id="smartcloud-static-publisher-admin"></div>';
    }

    /** Reuse the native bundle when the hub renders this plugin inline. */
    public function enqueueProductDetails(): void
    {
        $this->enqueueAssets($this->adminPageHook);
    }

    public function enqueueAssets(string $hook): void
    {
        // A unified product page requests both its summary extension and its
        // detailed application. They share one bundle and one bootstrap.
        if ($hook !== $this->adminPageHook || $this->assetsEnqueued) {
            return;
        }

        $scriptHandle = self::SLUG . '-admin';
        $scriptAbsPath = SMARTCLOUD_STATIC_PUBLISHER_PATH . 'admin/index.js';

        if (!file_exists($scriptAbsPath) || !is_readable($scriptAbsPath)) {
            wp_enqueue_style('wp-components');
            echo '<div class="notice notice-warning"><p>' .
                esc_html__('Static Publisher admin bundle is missing (admin/index.js). Reinstall the packaged plugin, or rebuild from source with yarn run build-wp dist in the admin project.', 'smartcloud-static-publisher') .
                '</p></div>';
            return;
        }

        $asset = array('dependencies' => array(), 'version' => VERSION);
        $assetPath = SMARTCLOUD_STATIC_PUBLISHER_PATH . 'admin/index.asset.php';
        if (file_exists($assetPath)) {
            $loaded = require $assetPath;
            if (is_array($loaded)) {
                $asset = array_merge($asset, $loaded);
            }
        }

        $dependencies = isset($asset['dependencies']) && is_array($asset['dependencies']) ? $asset['dependencies'] : array();
        if (!in_array('wp-i18n', $dependencies, true)) {
            $dependencies[] = 'wp-i18n';
        }
        $dependencies = $this->getAdminScriptDependencies($dependencies);
        $version = isset($asset['version']) && is_string($asset['version']) ? $asset['version'] : VERSION;

        wp_enqueue_script(
            $scriptHandle,
            SMARTCLOUD_STATIC_PUBLISHER_URL . 'admin/index.js',
            $dependencies,
            $version,
            array('in_footer' => true, 'strategy' => 'defer')
        );

        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations(
                $scriptHandle,
                'smartcloud-static-publisher',
                SMARTCLOUD_STATIC_PUBLISHER_PATH . 'languages'
            );
        }

        $styleAbsPath = SMARTCLOUD_STATIC_PUBLISHER_PATH . 'admin/index.css';
        if (file_exists($styleAbsPath) && is_readable($styleAbsPath)) {
            wp_enqueue_style(
                self::SLUG . '-admin-style',
                SMARTCLOUD_STATIC_PUBLISHER_URL . 'admin/index.css',
                array(),
                $version
            );
        }

        $this->enqueueMantineVendorStyle($version);

        $bootstrap = array(
            'key' => self::SLUG,
            'version' => VERSION,
            'restUrl' => rest_url(self::REST_NAMESPACE),
            'nonce' => wp_create_nonce('wp_rest'),
            'apiBase' => $this->plugin->getWpSuiteRuntimeConfig()['apiBase'] ?? '',
            'settings' => $this->plugin->getConfig(),
            'runtime' => array(
                'paths' => $this->plugin->getRuntimeRelativePaths(),
            ),
            'wpOrgCompliance' => array(
                'supportsNodeRunner' => true,
                'phpExecDisabled' => true,
            ),
        );

        $inline = '(function () {
const __staticPublisherGlobal = (typeof globalThis !== "undefined") ? globalThis : window;
__staticPublisherGlobal.WpSuite = __staticPublisherGlobal.WpSuite ?? {};
__staticPublisherGlobal.WpSuite.plugins = __staticPublisherGlobal.WpSuite.plugins ?? {};
__staticPublisherGlobal.WpSuite.events = __staticPublisherGlobal.WpSuite.events ?? {
  emit: (type, detail) => window.dispatchEvent(new CustomEvent(type, { detail })),
  on: (type, cb, opts) => window.addEventListener(type, cb, opts),
};
__staticPublisherGlobal.WpSuite.plugins.staticPublisher = __staticPublisherGlobal.WpSuite.plugins.staticPublisher ?? {};
Object.assign(__staticPublisherGlobal.WpSuite.plugins.staticPublisher, ' . wp_json_encode($bootstrap, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');
})();
var WpSuite = (typeof globalThis !== "undefined" ? globalThis : window).WpSuite;';

        wp_add_inline_script($scriptHandle, $inline, 'before');
        $this->assetsEnqueued = true;
    }

    public function registerRestRoutes(): void
    {
        require_once dirname(__DIR__, basename(__DIR__) === 'php' ? 2 : 1) . '/includes/class-journal-admin.php';
        (new \SmartCloud\WPSuite\StaticPublisher\JournalAdmin($this->plugin))->registerRoutes();

        register_rest_route(self::REST_NAMESPACE, '/state', array(
            'methods' => 'GET',
            'permission_callback' => array($this, 'canManageRead'),
            'callback' => array($this, 'handleGetState'),
        ));

        register_rest_route(self::REST_NAMESPACE, '/content-sync/post-types', array(
            'methods' => 'GET',
            'permission_callback' => array($this, 'canManageRead'),
            'callback' => array($this, 'handleGetContentSyncPostTypes'),
        ));

        register_rest_route(self::REST_NAMESPACE, '/config', array(
            array(
                'methods' => 'GET',
                'permission_callback' => array($this, 'canManageRead'),
                'callback' => array($this, 'handleGetConfig'),
            ),
            array(
                'methods' => 'POST',
                'permission_callback' => array($this, 'canManageWrite'),
                'callback' => array($this, 'handleSaveConfig'),
            ),
        ));

        register_rest_route(self::REST_NAMESPACE, '/change-token-revision', array(
            'methods' => 'POST',
            'permission_callback' => array($this, 'canManageWrite'),
            'callback' => array($this, 'handleBumpChangeTokenRevision'),
        ));

        register_rest_route(self::REST_NAMESPACE, '/jobs', array(
            'methods' => 'POST',
            'permission_callback' => array($this, 'canManageWrite'),
            'callback' => array($this, 'handleQueueJob'),
        ));

        register_rest_route(self::REST_NAMESPACE, '/jobs/(?P<id>[a-zA-Z0-9-]+)', array(
            'methods' => 'DELETE',
            'permission_callback' => array($this, 'canManageWrite'),
            'callback' => array($this, 'handleDeleteJob'),
        ));

        register_rest_route(self::REST_NAMESPACE, '/jobs/(?P<id>[a-zA-Z0-9-]+)/download-config', array(
            'methods' => 'GET',
            'permission_callback' => array($this, 'canManageRead'),
            'callback' => array($this, 'handleDownloadJobConfig'),
        ));

        register_rest_route(self::REST_NAMESPACE, '/jobs/current/stop', array(
            'methods' => 'POST',
            'permission_callback' => array($this, 'canManageWrite'),
            'callback' => array($this, 'handleStopCurrentJob'),
        ));

        register_rest_route(self::REST_NAMESPACE, '/logs', array(
            array(
                'methods' => 'GET',
                'permission_callback' => array($this, 'canManageRead'),
                'callback' => array($this, 'handleGetLogs'),
            ),
            array(
                'methods' => 'DELETE',
                'permission_callback' => array($this, 'canManageWrite'),
                'callback' => array($this, 'handleClearLogs'),
            ),
        ));

        register_rest_route(self::REST_NAMESPACE, '/dirs', array(
            'methods' => 'GET',
            'permission_callback' => array($this, 'canManageRead'),
            'callback' => array($this, 'handleBrowseDirs'),
        ));

        register_rest_route(self::REST_NAMESPACE, '/audit', array(
            'methods' => 'GET',
            'permission_callback' => array($this, 'canManageRead'),
            'callback' => array($this, 'handleGetAuditLog'),
        ));

        register_rest_route(self::REST_NAMESPACE, '/audit/artifacts/download', array(
            'methods' => 'GET',
            'permission_callback' => array($this, 'canManageRead'),
            'callback' => array($this, 'handleDownloadAuditArtifact'),
        ));
    }

    public function canManageRead(): bool
    {
        return current_user_can('manage_options');
    }

    public function canManageWrite(): bool
    {
        return current_user_can('manage_options');
    }

    public function handleGetState(): WP_REST_Response
    {
        $this->plugin->ingestRuntimeAuditEvents();
        $paths = $this->plugin->getRuntimePaths();
        $currentRun = $this->plugin->sanitizeJobForState($this->plugin->readJsonFile($paths['currentRun']));
        $currentProgress = $this->plugin->readJsonFile($paths['currentProgress']);
        $currentCrawlEvent = $this->plugin->readJsonFile($paths['currentCrawlEvent']);
        $lastRun = $this->plugin->sanitizeJobForState($this->plugin->readJsonFile($paths['lastRun']));
        $queue = $this->plugin->readQueue();
        $storedConfig = get_option(\SmartCloud\WPSuite\StaticPublisher\BackendProfile::optionName(self::OPTION_KEY), null);
        $state = array(
            'config' => $this->plugin->getResolvedConfig(),
            'hasSavedConfiguration' => is_array($storedConfig),
            'currentRun' => $currentRun,
            'currentProgress' => is_array($currentProgress) ? $currentProgress : null,
            'currentCrawlEvent' => is_array($currentCrawlEvent) ? $currentCrawlEvent : null,
            'lastRun' => $lastRun,
            'schedulerState' => $this->plugin->readJsonFile($paths['schedulerState']),
            'queueRunnerHeartbeat' => $this->plugin->readJsonFile($paths['queueRunnerHeartbeat']),
            'deployDiff' => $this->plugin->readJsonFile($paths['deployDiff']),
            'contentSync' => array(
                'state' => $this->plugin->readJsonFile($paths['contentSyncState']),
                'current' => $this->plugin->readJsonFile($paths['contentSyncCurrent']),
                'checkpoint' => $this->plugin->readJsonFile($paths['contentSyncCheckpoint']),
                'baseline' => $this->plugin->readJsonFile($paths['contentSyncBaseline']),
            ),
            'lockActive' => file_exists($paths['lock']),
            'queueLength' => count($queue),
            'queueItems' => array_map(array($this->plugin, 'sanitizeJobForState'), $queue),
            'availableLogs' => $this->plugin->listLogFiles(),
            'stopRequest' => $this->plugin->getActiveStopRequest($currentRun),
        );

        return new WP_REST_Response($state, 200);
    }

    public function handleGetContentSyncPostTypes(): WP_REST_Response
    {
        if (!function_exists('is_plugin_active_for_network')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $networkActive = is_multisite() && is_plugin_active_for_network('smartcloud-static-publisher/smartcloud-static-publisher.php');
        $itemsBySlug = array();
        $collect = static function () use (&$itemsBySlug): void {
            $objects = get_post_types(array(
                'public' => true,
            ), 'objects');
            foreach (is_array($objects) ? $objects : array() as $slug => $object) {
                if (!ContentChangeJournal::isSupportedPostType($object)) {
                    continue;
                }
                $name = sanitize_key((string) $slug);
                if ($name === '') {
                    continue;
                }
                $existing = $itemsBySlug[$name] ?? array('siteCount' => 0);
                $itemsBySlug[$name] = array(
                    'slug' => $name,
                    'label' => sanitize_text_field((string) ($object->labels->singular_name ?? $object->label ?? $name)),
                    'hasArchive' => !empty($existing['hasArchive']) || !empty($object->has_archive),
                    'hierarchical' => !empty($existing['hierarchical']) || !empty($object->hierarchical),
                    'siteCount' => (int) ($existing['siteCount'] ?? 0) + 1,
                );
            }
        };
        $collect();
        if ($networkActive) {
            $originBlogId = get_current_blog_id();
            foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $blogId) {
                if ((int) $blogId === $originBlogId) {
                    continue;
                }
                switch_to_blog((int) $blogId);
                try {
                    $collect();
                } finally {
                    restore_current_blog();
                }
            }
            global $wpdb;
            $journalTable = $wpdb->base_prefix . 'smartcloud_static_publisher_content_events';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This live administrative journal snapshot must include newly recorded post types.
            $journaledPostTypes = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT post_type FROM %i', $journalTable));
            foreach (is_array($journaledPostTypes) ? $journaledPostTypes : array() as $journaledPostType) {
                $name = sanitize_key((string) $journaledPostType);
                if ($name === '' || isset($itemsBySlug[$name])) {
                    continue;
                }
                $itemsBySlug[$name] = array(
                    'slug' => $name,
                    'label' => $name,
                    'hasArchive' => false,
                    'hierarchical' => false,
                    'siteCount' => 0,
                );
            }
        }
        $items = array_values($itemsBySlug);

        usort($items, static function (array $left, array $right): int {
            return strcasecmp((string) ($left['label'] ?? ''), (string) ($right['label'] ?? ''));
        });

        return new WP_REST_Response(array(
            'items' => $items,
            'multisite' => is_multisite(),
            'networkActive' => $networkActive,
        ), 200);
    }

    public function handleGetConfig(): WP_REST_Response
    {
        return new WP_REST_Response(array('config' => $this->plugin->getResolvedConfig()), 200);
    }

    public function registerDeploymentCandidate(array $adapters): array
    {
        $adapters['publisher'] = array(
            'sections' => array($this, 'deploymentCandidateSections'),
            'apply' => array($this, 'applyDeploymentCandidate'),
        );
        return $adapters;
    }

    public function deploymentCandidateSections(array $fields): array
    {
        if (!$this->canManageRead()) return array();
        $target = self::deploymentCandidateTarget($fields);
        if ($target === null) return array();
        $rows = $this->deploymentCandidateRows($this->plugin->getConfig(), $target);
        if (!$rows) return array();
        return array(
            'target' => array(
                'title' => __('Static Publisher publishing destination', 'smartcloud-static-publisher'),
                'defaultSelected' => false,
                'rows' => $rows,
            ),
        );
    }

    public function applyDeploymentCandidate(string $section, array $fields, ?array $reviewedRows = null): bool|\WP_Error
    {
        if (!$this->canManageWrite()) {
            return new \WP_Error('publisher_candidate_forbidden', __('You cannot change the publishing destination.', 'smartcloud-static-publisher'), array('status' => 403));
        }
        $target = self::deploymentCandidateTarget($fields);
        if ($section !== 'target' || $target === null) {
            return new \WP_Error('publisher_candidate_invalid', __('The suggested publishing destination is invalid.', 'smartcloud-static-publisher'), array('status' => 400));
        }
        $stage = 'lock';
        try {
            $result = $this->plugin->withQueueMutationLock(function () use ($target, $reviewedRows, &$stage) {
                $current = $this->plugin->getConfig();
                $rows = $this->deploymentCandidateRows($current, $target);
                if ($reviewedRows !== null && $reviewedRows !== $rows) {
                    return new \WP_Error('publisher_candidate_conflict', __('The publishing destination changed. Review the current values before saving.', 'smartcloud-static-publisher'), array('status' => 409));
                }
                if (!$rows) return true;
                $current['targetOrigin'] = $target['targetOrigin'];
                foreach (array('bucket', 'prefix', 'region') as $key) {
                    if ($key === 'prefix' && rtrim((string) ($current['s3']['prefix'] ?? ''), '/') === $target['prefix']) {
                        continue;
                    }
                    $current['s3'][$key] = $target[$key];
                }
                $current['cloudFront']['distributionId'] = $target['distributionId'];
                $this->persistConfigLocked($current, $stage);
                return true;
            });
            return $result;
        } catch (\Throwable $error) {
            $failure = $this->saveFailureResponse($error, $stage);
            return new \WP_Error('publisher_candidate_save_failed', $failure->get_data()['message'], array('status' => $failure->get_status()));
        }
    }

    private static function deploymentCandidateTarget(array $fields): ?array
    {
        $patterns = array(
            'targetOrigin' => '~^https://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$~D',
            'bucket' => '/^(?!\d+\.\d+\.\d+\.\d+$)[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/D',
            'prefix' => '~^[a-zA-Z0-9._-]+(?:/[a-zA-Z0-9._-]+)*$~D',
            'region' => '/^[a-z]{2}(?:-[a-z]+)+-[0-9]+$/D',
            'distributionId' => '/^E[A-Z0-9]{1,30}$/D',
        );
        $target = array();
        foreach ($patterns as $key => $pattern) {
            $value = $fields[$key] ?? null;
            if (!is_string($value) || strlen($value) > 256 || !preg_match($pattern, $value)) return null;
            $target[$key] = $value;
        }
        if (array_intersect(array('.', '..'), explode('/', $target['prefix']))) return null;
        return $target;
    }

    private function deploymentCandidateRows(array $current, array $target): array
    {
        $values = array(
            'targetOrigin' => array(__('Target origin', 'smartcloud-static-publisher'), $current['targetOrigin'] ?? ''),
            'bucket' => array(__('S3 bucket', 'smartcloud-static-publisher'), $current['s3']['bucket'] ?? ''),
            'prefix' => array(__('S3 prefix', 'smartcloud-static-publisher'), $current['s3']['prefix'] ?? ''),
            'region' => array(__('S3 region', 'smartcloud-static-publisher'), $current['s3']['region'] ?? ''),
            'distributionId' => array(__('CloudFront distribution ID', 'smartcloud-static-publisher'), $current['cloudFront']['distributionId'] ?? ''),
        );
        $rows = array();
        foreach ($values as $key => [$label, $saved]) {
            $comparable = $key === 'prefix' && is_string($saved) ? rtrim($saved, '/') : $saved;
            if ($comparable !== $target[$key]) {
                $rows[] = array('key' => $key, 'label' => $label, 'current' => $saved, 'proposed' => $target[$key]);
            }
        }
        return $rows;
    }

    public function handleSaveConfig(WP_REST_Request $request): WP_REST_Response
    {
        $stage = 'lock';
        try {
            return $this->plugin->withQueueMutationLock(function () use ($request, &$stage) {
                return $this->saveConfigLocked($request, $stage);
            });
        } catch (\Throwable $error) {
            return $this->saveFailureResponse($error, $stage);
        }
    }

    /** Narrow ability entry point; authorization and revision are checked again before persistence. */
    public function updateConfigForAbility(array $values, string $revision): array|\WP_Error
    {
        if (!(new \SmartCloud\WPSuite\StaticPublisher\JobAbilities($this->plugin))->canWriteConfig()) {
            return new \WP_Error('publisher_config_forbidden', __('You cannot update publishing configuration.', 'smartcloud-static-publisher'), array('status' => 403));
        }
        if (!\SmartCloud\WPSuite\StaticPublisher\JobAbilities::validConfigPatch($values) || !preg_match('/^[a-f0-9]{64}$/D', $revision)) {
            return new \WP_Error('publisher_config_invalid', __('Invalid publishing configuration.', 'smartcloud-static-publisher'), array('status' => 400));
        }
        $stage = 'lock';
        try {
            return $this->plugin->withQueueMutationLock(function () use ($values, $revision, &$stage) {
                $option = \SmartCloud\WPSuite\StaticPublisher\BackendProfile::optionName(self::OPTION_KEY);
                // A request may have read the old value while waiting for the lock.
                wp_cache_delete($option, 'options');
                wp_cache_delete('alloptions', 'options');
                wp_cache_delete('notoptions', 'options');
                $stored = get_option($option, null);
                $currentRevision = hash_hmac('sha256', (string) wp_json_encode($stored), wp_salt('auth'));
                if (!hash_equals($currentRevision, $revision)) {
                    return new \WP_Error('publisher_config_conflict', __('Publishing settings changed. Read them again before saving.', 'smartcloud-static-publisher'), array('status' => 409));
                }
                if (!is_array($stored)) {
                    return new \WP_Error('publisher_config_setup_required', __('Save the publishing setup before applying changes.', 'smartcloud-static-publisher'), array('status' => 409));
                }
                $expected = array_replace($stored, $values);
                if ($expected !== $stored) {
                    $candidate = array_replace($this->plugin->getConfig(), $values);
                    // Refuse legacy or unknown settings that native sanitization would otherwise rewrite.
                    $sanitized = $this->plugin->stripRuntimeOnlyConfigFromWpStorage($this->plugin->sanitizeConfig($candidate));
                    if ($sanitized !== $expected) {
                        return new \WP_Error('publisher_config_requires_native_save', __('Save the existing publishing setup in WordPress before applying changes.', 'smartcloud-static-publisher'), array('status' => 409));
                    }
                    $response = $this->persistConfigLocked($candidate, $stage);
                    if ($response->get_status() !== 200) {
                        return new \WP_Error('publisher_config_save_failed', __('Publishing settings could not be saved.', 'smartcloud-static-publisher'), array('status' => $response->get_status()));
                    }
                }
                $saved = get_option($option, null);
                if (!is_array($saved) || array_replace($saved, $values) !== $saved) {
                    return new \WP_Error('publisher_config_save_failed', __('Publishing settings could not be verified.', 'smartcloud-static-publisher'), array('status' => 500));
                }
                return array('revision' => hash_hmac('sha256', (string) wp_json_encode($saved), wp_salt('auth')), 'values' => $values);
            });
        } catch (\Throwable $error) {
            $response = $this->saveFailureResponse($error, $stage);
            $data = $response->get_data();
            return new \WP_Error((string) ($data['code'] ?? 'publisher_config_save_failed'), (string) ($data['message'] ?? __('Publishing settings could not be saved.', 'smartcloud-static-publisher')), array('status' => $response->get_status()));
        }
    }

    private function saveConfigLocked(WP_REST_Request $request, ?string &$stage = null): WP_REST_Response
    {
        $payload = $request->get_json_params();
        return $this->persistConfigLocked(is_array($payload) ? $payload : array(), $stage);
    }

    private function persistConfigLocked(array $data, ?string &$stage): WP_REST_Response
    {
        $stage = 'sanitize';
        $config = $this->plugin->sanitizeConfig($data);
        $resolvedConfig = $this->plugin->getResolvedConfig($config);

        $storedConfig = $this->plugin->stripRuntimeOnlyConfigFromWpStorage($config);
        $stage = 'runtime-build';
        $profile = \SmartCloud\WPSuite\StaticPublisher\BackendProfile::context();
        if ($profile !== null) {
            $runtime = $this->plugin->buildRuntimeConfig($config);
            $stage = 'target';
            \SmartCloud\WPSuite\StaticPublisher\BackendProfile::assertTarget($runtime);
            $stage = 'readiness';
            \SmartCloud\WPSuite\StaticPublisher\BackendProfile::assertRunnerReady();
        }
        $stage = 'db-write';
        $option = \SmartCloud\WPSuite\StaticPublisher\BackendProfile::optionName(self::OPTION_KEY);
        $previous = get_option($option, null);
        update_option($option, $storedConfig, false);
        if (get_option($option, null) !== $storedConfig) throw new \RuntimeException('Publisher configuration could not be saved.');
        $stage = 'runtime-persist';
        try { $this->plugin->persistRuntimeConfig($config); }
        catch (\Throwable $error) {
            if ($previous === null) delete_option($option); else update_option($option, $previous, false);
            throw $error;
        }

        return new WP_REST_Response(array(
            'success' => true,
            'config' => $resolvedConfig,
            'message' => __('Configuration saved.', 'smartcloud-static-publisher'),
        ), 200);
    }

    /** Never return or persist exception messages or request/configuration values. */
    private function saveFailureResponse(\Throwable $error, string $stage): WP_REST_Response
    {
        $stages = array('lock', 'sanitize', 'runtime-build', 'target', 'readiness', 'db-write', 'runtime-persist');
        if (!in_array($stage, $stages, true)) $stage = 'unknown';
        $code = 'publisher_save_failed';
        $status = 500;
        $message = __('Publishing settings could not be saved. Use the request ID to investigate the failed save.', 'smartcloud-static-publisher');
        // Exact static reasons only: an arbitrary runtime error is never a busy queue.
        if ($stage === 'lock' && get_class($error) === \RuntimeException::class && $error->getMessage() === 'Timed out acquiring queue mutation lock.') {
            $code = 'publisher_queue_busy';
            $status = 409;
            $message = __('Publishing configuration or queue is busy. Try again shortly.', 'smartcloud-static-publisher');
        } elseif ($stage === 'readiness' && get_class($error) === \RuntimeException::class && $error->getMessage() === 'Install and start the compatible backend-profile Publisher runner before publishing.') {
            $code = 'publisher_runner_unavailable';
            $status = 503;
            $message = __('The compatible Publisher runner is unavailable. Check its readiness and restart it before saving.', 'smartcloud-static-publisher');
        } elseif ($stage === 'target' && get_class($error) === \RuntimeException::class && $error->getMessage() === 'Install and start the backend-profile Lambda-compatible Publisher runner before enabling delegation.') {
            $code = 'publisher_profile_lambda_runner_required';
            $status = 503;
            $message = __('Install and start the backend-profile Lambda-compatible Publisher runner before enabling delegation.', 'smartcloud-static-publisher');
        } elseif ($stage === 'target' && get_class($error) === \RuntimeException::class && in_array($error->getMessage(), array(
            'Invalid replacement backend identity.', 'Configure the publishing region for this backend profile first.',
            'Invalid replacement backend API.',
            'Configure the publishing bucket and CloudFront distribution for this backend profile first.',
            'The publishing profile destinations overlap or could not be verified.',
            'The publishing target does not match this backend profile.',
        ), true)) {
            $code = 'publisher_target_invalid';
            $status = 422;
            $message = __('The publishing destination is invalid for this backend profile. Check its address, bucket, region, distribution and worker settings.', 'smartcloud-static-publisher');
        } elseif ($stage === 'runtime-persist' && get_class($error) === \RuntimeException::class && in_array($error->getMessage(), array(
            'Publisher runtime directory unavailable.', 'Publisher runtime configuration invalid.',
            'Publisher runtime configuration could not be persisted.', 'Publisher runtime configuration verification failed.',
            'Publisher binding registry unavailable.', 'Publisher binding directory unavailable.',
            'Publisher binding registry lock unavailable.', 'Invalid current Publisher binding.',
            'Current Publisher binding is stale.', 'Publisher binding registry write failed.',
        ), true)) {
            $code = 'publisher_runtime_persist_failed';
            $message = __('Publisher could not persist its runtime configuration. Check the runtime directory and current binding files.', 'smartcloud-static-publisher');
        } elseif ($stage === 'db-write' && get_class($error) === \RuntimeException::class && $error->getMessage() === 'Publisher configuration could not be saved.') {
            $code = 'publisher_configuration_store_failed';
            $message = __('Publisher could not verify the saved WordPress settings. Use the request ID to investigate.', 'smartcloud-static-publisher');
        }
        $exceptionClass = get_class($error);
        if (!in_array($exceptionClass, array('RuntimeException', 'InvalidArgumentException', 'TypeError', 'ValueError', 'JsonException', 'ErrorException', 'Error', 'Exception'), true)) $exceptionClass = 'Throwable';
        $file = preg_replace('/[^A-Za-z0-9_.-]/', '', basename($error->getFile()));
        $diagnostic = array(
            'code' => $code, 'stage' => $stage, 'requestId' => wp_generate_uuid4(),
            'exceptionClass' => $exceptionClass, 'file' => substr((string) $file, 0, 120), 'line' => max(0, $error->getLine()),
        );
        try {
            $key = \SmartCloud\WPSuite\StaticPublisher\BackendProfile::optionName('smartcloud_static_publisher_last_save_diagnostic');
            set_transient($key, $diagnostic, HOUR_IN_SECONDS);
        } catch (\Throwable $telemetryError) {
            // Diagnostic storage must never mask the original failure response.
        }
        return new WP_REST_Response(array_merge(array('message' => $message), $diagnostic), $status);
    }

    public function handleBumpChangeTokenRevision(): WP_REST_Response
    {
        $revision = $this->plugin->bumpChangeTokenRevision('manual-admin');

        return new WP_REST_Response(array(
            'success' => true,
            'revision' => max(0, (int) ($revision['revision'] ?? 0)),
            'updatedAt' => sanitize_text_field((string) ($revision['updatedAt'] ?? '')),
            'message' => __('All page change tokens were invalidated. The next incremental crawl will render them again.', 'smartcloud-static-publisher'),
        ), 200);
    }

    public function handleQueueJob(WP_REST_Request $request): WP_REST_Response
    {
        $payload = $request->get_json_params();
        $data = is_array($payload) ? $payload : array();
        $result = $this->plugin->enqueueStandardJob($data, 'wp-admin', get_current_user_id());
        if (is_wp_error($result)) {
            $errorData = $result->get_error_data();
            $status = is_array($errorData) ? max(400, (int) ($errorData['status'] ?? 400)) : 400;
            return new WP_REST_Response(array(
                'success' => false,
                'code' => $result->get_error_code(),
                'message' => $result->get_error_message(),
            ), $status);
        }

        return new WP_REST_Response($result, 200);
    }

    public function handleDeleteJob(WP_REST_Request $request): WP_REST_Response
    {
        $jobId = sanitize_text_field((string) $request->get_param('id'));
        if ($jobId === '') {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Invalid job id.', 'smartcloud-static-publisher'),
            ), 400);
        }

        $deletedJob = null;
        $contentSyncAbandoned = false;
        $paths = $this->plugin->getRuntimePaths();

        try {
            $queueLength = $this->plugin->withQueueMutationLock(function () use ($jobId, $paths, &$deletedJob, &$contentSyncAbandoned) {
                $queue = $this->plugin->readQueue();
                $nextQueue = array();

                foreach ($queue as $job) {
                    if (!is_array($job)) {
                        continue;
                    }
                    $id = isset($job['id']) ? sanitize_text_field((string) $job['id']) : '';
                    if ($id !== '' && $id === $jobId && $deletedJob === null) {
                        $deletedJob = $job;
                        continue;
                    }
                    $nextQueue[] = $job;
                }

                if (!is_array($deletedJob)) {
                    return null;
                }

                if (($deletedJob['command'] ?? '') === 'content-sync') {
                    $contentSyncAbandoned = $this->abandonQueuedContentSyncState($deletedJob, $paths);
                }
                $this->plugin->writeJsonFile($paths['queue'], array_values($nextQueue));
                return count($nextQueue);
            });
        } catch (\RuntimeException $error) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Queue is busy. Please try again in a moment.', 'smartcloud-static-publisher'),
            ), 409);
        }

        if (!is_array($deletedJob)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Queued job not found.', 'smartcloud-static-publisher'),
            ), 404);
        }

        $this->plugin->appendAuditLogEntry(array(
            'eventType' => 'job-deleted',
            'status' => 'success',
            'actorSource' => 'wp-admin',
            'actorUserId' => get_current_user_id(),
            'jobId' => (string) ($deletedJob['id'] ?? $jobId),
            'command' => isset($deletedJob['command']) ? (string) $deletedJob['command'] : '',
            'message' => __('Queued job deleted from admin UI.', 'smartcloud-static-publisher'),
            'details' => array(
                'queueLength' => $queueLength,
                'contentSyncAbandoned' => $contentSyncAbandoned,
                'journalCursorPreserved' => $contentSyncAbandoned,
            ),
        ));

        if ($contentSyncAbandoned) {
            $this->plugin->appendAuditLogEntry(array(
                'eventType' => 'content-sync-abandoned',
                'status' => 'info',
                'actorSource' => 'wp-admin',
                'actorUserId' => get_current_user_id(),
                'jobId' => (string) ($deletedJob['id'] ?? $jobId),
                'command' => 'content-sync',
                'message' => __('Queued content-sync retry was abandoned; unacknowledged journal work remains discoverable.', 'smartcloud-static-publisher'),
                'details' => array(
                    'coalesceKey' => (string) ($deletedJob['coalesceKey'] ?? ''),
                    'journalCursorPreserved' => true,
                ),
            ));
        }

        return new WP_REST_Response(array(
            'success' => true,
            'job' => $this->plugin->sanitizeJobForState($deletedJob),
            'queueLength' => $queueLength,
            'message' => $contentSyncAbandoned
                ? __('Content-sync retry abandoned. Its unacknowledged journal range can be rediscovered by the scheduler.', 'smartcloud-static-publisher')
                : __('Queued job deleted.', 'smartcloud-static-publisher'),
        ), 200);
    }

    private function abandonQueuedContentSyncState(array $job, array $paths): bool
    {
        $current = $this->plugin->readJsonFile((string) ($paths['contentSyncCurrent'] ?? ''));
        $jobId = sanitize_text_field((string) ($job['id'] ?? ''));
        if (!is_array($current) || $jobId === '' || (string) ($current['jobId'] ?? '') !== $jobId) {
            return false;
        }

        foreach (array(
            'contentSyncCurrent',
            'contentSyncImpactPlan',
            'contentSyncCheckpoint',
            'contentSyncCandidateManifest',
            'contentSyncInvalidation',
            'deployPlan',
        ) as $pathKey) {
            $file = (string) ($paths[$pathKey] ?? '');
            if ($file !== '' && is_file($file)) {
                wp_delete_file($file);
                clearstatcache(true, $file);
                if (!is_file($file)) {
                    continue;
                }
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal control-flow exception is caught without rendering this message; the REST handler returns its own JSON response.
                throw new \RuntimeException(__('Content-sync state cleanup failed.', 'smartcloud-static-publisher'));
            }
        }

        $coalesceKey = sanitize_text_field((string) ($job['coalesceKey'] ?? $current['coalesceKey'] ?? ''));
        $statePath = (string) ($paths['contentSyncState'] ?? '');
        $state = $this->plugin->readJsonFile($statePath);
        if ($coalesceKey !== '' && is_array($state) && is_array($state['rules'][$coalesceKey] ?? null)) {
            $state['updatedAt'] = gmdate('c');
            $state['rules'][$coalesceKey]['retryAttempt'] = 0;
            $state['rules'][$coalesceKey]['nextRetryAt'] = null;
            $state['rules'][$coalesceKey]['lastError'] = null;
            $state['rules'][$coalesceKey]['trailingWorkDetected'] = true;
            $this->plugin->writeJsonFile($statePath, $state);
        }

        return true;
    }

    public function handleDownloadJobConfig(WP_REST_Request $request): WP_REST_Response
    {
        $jobId = sanitize_text_field((string) $request->get_param('id'));
        if ($jobId === '') {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Invalid job id.', 'smartcloud-static-publisher'),
            ), 400);
        }

        $job = $this->plugin->findQueuedJobById($jobId);
        if (!is_array($job)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Queued job not found.', 'smartcloud-static-publisher'),
            ), 404);
        }
        if (($job['command'] ?? '') === 'content-sync') {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Content-sync depends on the queue runner runtime state and cannot be replayed from a downloaded config alone.', 'smartcloud-static-publisher'),
            ), 409);
        }

        $payload = $this->plugin->buildJobDownloadPayload(
            $job,
            $this->plugin->buildRuntimeConfig(
                $this->plugin->getConfig(),
                (string) ($job['deploymentProfile'] ?? '')
            )
        );

        return new WP_REST_Response(array(
            'success' => true,
            'fileName' => 'static-publisher-job-' . $jobId . '.json',
            'content' => $payload,
        ), 200);
    }

    public function handleStopCurrentJob(WP_REST_Request $request): WP_REST_Response
    {
        $paths = $this->plugin->getRuntimePaths();
        $currentRun = $this->plugin->sanitizeJobForState($this->plugin->readJsonFile($paths['currentRun']));

        if (!is_array($currentRun) || (($currentRun['status'] ?? '') !== 'running') || empty($currentRun['id'])) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('There is no active running job to stop.', 'smartcloud-static-publisher'),
            ), 409);
        }

        $existing = $this->plugin->getActiveStopRequest($currentRun);
        if (is_array($existing)) {
            return new WP_REST_Response(array(
                'success' => true,
                'alreadyRequested' => true,
                'message' => __('Stop is already requested. The runner will stop the job when the current step exits and leave it out of the queue.', 'smartcloud-static-publisher'),
            ), 200);
        }

        $user = wp_get_current_user();
        $this->plugin->writeJsonFile((string) ($paths['stopRequest'] ?? ''), array(
            'requestedAt' => gmdate('c'),
            'targetJobId' => sanitize_text_field((string) ($currentRun['id'] ?? '')),
            'targetJobCommand' => sanitize_text_field((string) ($currentRun['command'] ?? '')),
            'mode' => 'stop',
            'requestedByUserId' => get_current_user_id() ?: null,
            'requestedByLogin' => $user instanceof \WP_User ? sanitize_text_field((string) $user->user_login) : '',
        ));

        return new WP_REST_Response(array(
            'success' => true,
            'message' => __('Stop requested. The queue runner will stop the active step and leave the job out of the queue.', 'smartcloud-static-publisher'),
        ), 200);
    }

    public function handleGetLogs(WP_REST_Request $request): WP_REST_Response
    {
        $file = trim((string) $request->get_param('file'));
        $full = rest_sanitize_boolean($request->get_param('full'));
        $logs = $this->plugin->listLogFiles();

        if ($file === '') {
            return new WP_REST_Response(array('files' => $logs), 200);
        }

        if (!in_array($file, $logs, true)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Log file not found.', 'smartcloud-static-publisher'),
            ), 404);
        }

        $path = $this->plugin->resolveLogFilePath($file);
        $preview = array(
            'contents' => '',
            'truncated' => false,
            'fileSize' => 0,
            'returnedSize' => 0,
            'limit' => 0,
        );
        if (is_string($path) && file_exists($path) && is_readable($path)) {
            $preview = $this->plugin->readLogContents($path, $file, $full);
        }

        return new WP_REST_Response(array(
            'file' => $file,
            'contents' => (string) $preview['contents'],
            'truncated' => !empty($preview['truncated']),
            'fileSize' => (int) $preview['fileSize'],
            'returnedSize' => (int) $preview['returnedSize'],
            'limit' => (int) $preview['limit'],
        ), 200);
    }

    public function handleClearLogs(WP_REST_Request $request): WP_REST_Response
    {
        $paths = $this->plugin->getRuntimePaths();
        $currentRun = $this->plugin->sanitizeJobForState($this->plugin->readJsonFile($paths['currentRun']));

        if (is_array($currentRun) && (($currentRun['status'] ?? '') === 'running')) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('A job is currently running. Stop the active job before clearing logs.', 'smartcloud-static-publisher'),
            ), 409);
        }

        $logs = $this->plugin->listLogFiles();
        if (empty($logs)) {
            return new WP_REST_Response(array(
                'success' => true,
                'deleted' => 0,
                'message' => __('No log files to clear.', 'smartcloud-static-publisher'),
            ), 200);
        }

        $deleted = 0;
        foreach ($logs as $file) {
            $path = $this->plugin->resolveLogFilePath((string) $file);
            if (!is_string($path) || !is_file($path)) {
                continue;
            }
            if ($this->plugin->deleteFile($path)) {
                $deleted++;
            }
        }

        return new WP_REST_Response(array(
            'success' => true,
            'deleted' => $deleted,
            'message' => sprintf(
                /* translators: %d: number of log files deleted. */
                __('Cleared %d log file(s).', 'smartcloud-static-publisher'),
                $deleted
            ),
        ), 200);
    }

    public function handleBrowseDirs(WP_REST_Request $request): WP_REST_Response
    {
        $upload = wp_get_upload_dir();
        $storageRoot = wp_normalize_path(
            trailingslashit($upload['basedir']) . 'smartcloud-static-publisher'
        );

        $pathParam = $request->get_param('path');
        $relPath = is_string($pathParam) ? trim($pathParam) : '';

        if ($relPath !== '') {
            $relPath = $this->plugin->normalizeStorageRelativePath($relPath, '');
        }

        $absPath = wp_normalize_path(
            $relPath !== '' ? $storageRoot . '/' . $relPath : $storageRoot
        );

        if (strpos(trailingslashit($absPath), trailingslashit($storageRoot)) !== 0) {
            return new WP_REST_Response(array('path' => '', 'dirs' => array()), 200);
        }

        $dirs = array();
        if (is_dir($absPath)) {
            $entries = scandir($absPath);
            if (is_array($entries)) {
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    if (is_dir($absPath . '/' . $entry)) {
                        $dirs[] = $entry;
                    }
                }
            }
        }

        sort($dirs);

        return new WP_REST_Response(array(
            'path' => $relPath,
            'dirs' => $dirs,
        ), 200);
    }

    public function handleGetAuditLog(WP_REST_Request $request): WP_REST_Response
    {
        $this->plugin->ingestRuntimeAuditEvents();

        $page = max(1, absint($request->get_param('page') ?? 1));
        $pageSize = max(1, min(100, absint($request->get_param('pageSize') ?? 25)));
        $eventType = sanitize_text_field((string) ($request->get_param('eventType') ?? ''));
        $status = sanitize_text_field((string) ($request->get_param('status') ?? ''));
        $jobId = sanitize_text_field((string) ($request->get_param('jobId') ?? ''));
        $search = sanitize_text_field((string) ($request->get_param('search') ?? ''));

        $entries = $this->plugin->getAuditLogEntries();
        $filtered = array_values(array_filter($entries, function ($entry) use ($eventType, $status, $jobId, $search): bool {
            if (!is_array($entry)) {
                return false;
            }

            if ($eventType !== '' && (($entry['eventType'] ?? '') !== $eventType)) {
                return false;
            }

            if ($status !== '' && (($entry['status'] ?? '') !== $status)) {
                return false;
            }

            if ($jobId !== '' && (($entry['jobId'] ?? '') !== $jobId)) {
                return false;
            }

            if ($search !== '') {
                $needle = strtolower($search);
                $haystack = strtolower(wp_json_encode($entry) ?: '');
                if ($haystack === '' || strpos($haystack, $needle) === false) {
                    return false;
                }
            }

            return true;
        }));

        $total = count($filtered);
        $totalPages = max(1, (int) ceil($total / $pageSize));
        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $offset = ($page - 1) * $pageSize;
        $items = array_slice($filtered, $offset, $pageSize);
        $items = array_values(array_map(array($this->plugin, 'enrichAuditLogEntryForResponse'), $items));

        return new WP_REST_Response(array(
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'totalPages' => $totalPages,
        ), 200);
    }

    public function handleDownloadAuditArtifact(WP_REST_Request $request)
    {
        $archiveKey = sanitize_file_name((string) ($request->get_param('archive') ?? ''));
        $file = trim((string) ($request->get_param('file') ?? ''));
        $path = $this->plugin->resolveAuditArchiveFilePath($archiveKey, $file);

        if (!is_string($path) || !is_file($path) || !is_readable($path)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Archived log artifact not found.', 'smartcloud-static-publisher'),
            ), 404);
        }

        $downloadName = sanitize_file_name($archiveKey . '-' . basename($path));
        if ($downloadName === '') {
            $downloadName = sanitize_file_name(basename($path));
        }

        $contents = $this->plugin->readFileContents($path);
        if (!is_string($contents)) {
            return new WP_REST_Response(array(
                'success' => false,
                'message' => __('Unable to read archived log artifact.', 'smartcloud-static-publisher'),
            ), 500);
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        nocache_headers();
        header('Content-Type: ' . $this->plugin->guessAuditArtifactContentType($path));
        header('Content-Disposition: attachment; filename="' . $downloadName . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));

        header('Content-Length: ' . (string) strlen($contents));

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Serving a validated download response.
        echo $contents;
        exit;
    }

    private function getAdminScriptDependencies(array $dependencies = array()): array
    {
        $vendorHandles = array(
            'smartcloud-wpsuite-webcrypto-vendor',
            'smartcloud-wpsuite-amplify-vendor',
            'smartcloud-wpsuite-mantine-vendor',
        );

        foreach ($vendorHandles as $handle) {
            if (wp_script_is($handle, 'registered') && !in_array($handle, $dependencies, true)) {
                $dependencies[] = $handle;
            }
        }

        return array_values(array_unique($dependencies));
    }

    private function enqueueMantineVendorStyle(string $version): void
    {
        if (!defined('SMARTCLOUD_WPSUITE_URL')) {
            return;
        }

        wp_enqueue_style(
            'smartcloud-wpsuite-mantine-vendor-style',
            SMARTCLOUD_WPSUITE_URL . 'assets/css/mantine-vendor.css',
            array(),
            $version
        );
    }
}
