<?php

namespace SmartCloud\WPSuite\StaticPublisher;

/** Allowlisted edits to the existing Foundation Publisher document. */
final class McpProConfiguration
{
    public static function schema(): array
    {
        $name = array('type' => 'string', 'pattern' => '^[A-Za-z][A-Za-z0-9_-]{0,62}$');
        $option = array('type' => 'object', 'additionalProperties' => false);
        return $option + array('required' => array('revision'), 'properties' => array(
            'revision' => array('type' => 'integer', 'minimum' => 0),
            'profile' => $option + array('required' => array('name', 'destinationProfile'), 'properties' => array(
                'name' => $name, 'destinationProfile' => $name, 'copyCacheFrom' => $name,
            )),
            'rule' => $option + array('required' => array('id', 'command', 'intervalMinutes'), 'properties' => array(
                'id' => $name,
                'command' => array('type' => 'string', 'enum' => array('crawl', 'publish', 'content-sync')),
                'intervalMinutes' => array('type' => 'integer', 'minimum' => 1, 'maximum' => 43200),
                'deploymentProfile' => $name,
                'crawlMode' => array('type' => 'string', 'enum' => array('full', 'incremental')),
                'postTypes' => array('type' => 'array', 'uniqueItems' => true, 'minItems' => 1, 'maxItems' => 20,
                    'items' => array('type' => 'string', 'pattern' => '^[a-z][a-z0-9_-]{0,19}$')),
                'listingPaths' => array('type' => 'array', 'uniqueItems' => true, 'maxItems' => 20,
                    'items' => array('type' => 'string', 'maxLength' => 160, 'pattern' => '^/[A-Za-z0-9_./~-]*$')),
            )),
        ));
    }

    public static function patch(\stdClass $settings, array $input): \stdClass|\WP_Error
    {
        if (count($input) !== 2 || !is_int($input['revision'] ?? null) || $input['revision'] < 0 ||
            (isset($input['profile']) === isset($input['rule']))) {
            return self::invalid('Supply the current revision and exactly one profile or rule.');
        }
        if (isset($settings->deploymentProfiles) && !is_object($settings->deploymentProfiles)) {
            return self::invalid('Review the existing Publisher profiles in WordPress before making this change.');
        }
        $profiles = $settings->deploymentProfiles ?? new \stdClass();
        if (isset($input['profile'])) {
            return is_array($input['profile']) ? self::addProfile($settings, $profiles, $input['profile']) : self::invalid('Invalid profile.');
        }
        return is_array($input['rule']) ? self::saveRule($settings, $profiles, $input['rule']) : self::invalid('Invalid rule.');
    }

    private static function name(mixed $value): bool
    {
        return is_string($value) && (bool) preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,62}\z/', $value) &&
            !in_array(strtolower($value), array('default', 'base', 'constructor', 'prototype'), true);
    }

    private static function addProfile(\stdClass $settings, \stdClass $profiles, array $input): \stdClass|\WP_Error
    {
        if (array_diff(array_keys($input), array('name', 'destinationProfile', 'copyCacheFrom')) ||
            !self::name($input['name'] ?? null) || !self::name($input['destinationProfile'] ?? null)) {
            return self::invalid('Choose a new profile name and an existing named destination.');
        }
        $name = $input['name'];
        if (property_exists($profiles, $name)) {
            return new \WP_Error('publisher_profile_exists', 'A profile with this name already exists.', array('status' => 409));
        }
        if (($settings->defaultDeploymentProfile ?? null) === $name) {
            return new \WP_Error('publisher_profile_requires_admin', 'This name is the current default destination.', array('status' => 409));
        }
        foreach ((array) ($settings->scheduler->rules ?? array()) as $rule) {
            if (!empty($rule->enabled) && ($rule->deploymentProfile ?? null) === $name) {
                return new \WP_Error('publisher_profile_requires_admin', 'An active rule already uses this destination name.', array('status' => 409));
            }
        }
        $destination = $profiles->{$input['destinationProfile']} ?? null;
        if (!is_object($destination) || !is_object($destination->s3 ?? null) || !is_string($destination->s3->bucket ?? null) ||
            $destination->s3->bucket === '' || !is_string($destination->targetOrigin ?? null) ||
            !str_starts_with($destination->targetOrigin, 'https://')) {
            return self::invalid('Choose a configured profile with its own HTTPS origin and S3 destination.');
        }
        $copy = $input['copyCacheFrom'] ?? null;
        $profile = clone $destination;
        if ($copy !== null) {
            if (!self::name($copy) || !is_object($profiles->{$copy} ?? null)) {
                return self::invalid('The source for cache settings does not exist.');
            }
            $profile->s3 = clone $destination->s3;
            foreach (array('htmlCacheControl', 'assetCacheControl') as $key) {
                $value = $profiles->{$copy}->s3->{$key} ?? null;
                if (is_string($value) && preg_match('/\A[A-Za-z0-9,= _-]{1,128}\z/', $value)) {
                    $profile->s3->{$key} = $value;
                }
            }
        }
        $settings = clone $settings;
        $settings->deploymentProfiles = clone $profiles;
        $settings->deploymentProfiles->{$name} = $profile;
        return $settings;
    }

    private static function saveRule(\stdClass $settings, \stdClass $profiles, array $input): \stdClass|\WP_Error
    {
        if (array_diff(array_keys($input), array('id', 'command', 'intervalMinutes', 'deploymentProfile', 'crawlMode', 'postTypes', 'listingPaths')) ||
            !self::name($input['id'] ?? null) || !in_array($input['command'] ?? null, array('crawl', 'publish', 'content-sync'), true) ||
            !is_int($input['intervalMinutes'] ?? null) || $input['intervalMinutes'] < 1 || $input['intervalMinutes'] > 43200) {
            return self::invalid('Invalid scheduler rule.');
        }
        $command = $input['command'];
        $target = $input['deploymentProfile'] ?? null;
        if ($target !== null && ($command === 'crawl' || !self::name($target) || !is_object($profiles->{$target} ?? null))) {
            return self::invalid('The selected deployment profile is not available for this command.');
        }
        $rule = array('id' => $input['id'], 'command' => $command, 'intervalMinutes' => $input['intervalMinutes'], 'enabled' => false);
        if ($target !== null) $rule['deploymentProfile'] = $target;
        if ($command === 'content-sync') {
            $types = $input['postTypes'] ?? null;
            $paths = $input['listingPaths'] ?? array();
            if (isset($input['crawlMode']) || !is_array($types) || !array_is_list($types) || !$types || count($types) > 20 ||
                !is_array($paths) || !array_is_list($paths) || count($paths) > 20) {
                return self::invalid('Content sync requires public post types and bounded local listing paths.');
            }
            foreach ($types as $type) {
                if (!is_string($type) || !preg_match('/\A[a-z][a-z0-9_-]{0,19}\z/', $type) || empty(get_post_type_object($type)->public)) {
                    return self::invalid('Content sync supports public post types only.');
                }
            }
            foreach ($paths as $path) {
                if (!is_string($path) || strlen($path) > 160 || !preg_match('~\A/[A-Za-z0-9_./\x7e-]*\z~', $path) ||
                    str_contains($path, '//') || preg_match('~(?:^|/)\.{1,2}(?:/|$)~D', $path)) {
                    return self::invalid('Use local listing paths without queries or path traversal.');
                }
            }
            $rule['postTypes'] = array_values(array_unique($types));
            $rule['listingPaths'] = array_values(array_unique($paths));
        } else {
            if (isset($input['postTypes']) || isset($input['listingPaths']) ||
                !in_array($input['crawlMode'] ?? 'incremental', array('full', 'incremental'), true)) {
                return self::invalid('Invalid crawl mode or options.');
            }
            $rule['crawlMode'] = $input['crawlMode'] ?? 'incremental';
        }
        $scheduler = $settings->scheduler ?? new \stdClass();
        if (!is_object($scheduler) || (isset($scheduler->rules) && !is_array($scheduler->rules))) {
            return self::invalid('Review the existing scheduler rules in WordPress.');
        }
        $rules = $scheduler->rules ?? array();
        foreach ($rules as $index => $existing) {
            if (($existing->id ?? null) !== $rule['id']) continue;
            if (!empty($existing->enabled) || ($existing->command ?? null) !== $command) {
                return new \WP_Error('publisher_rule_requires_admin', 'Edit active rules or change a rule command in WordPress.', array('status' => 409));
            }
            $saved = (object) array_replace(get_object_vars($existing), $rule);
            if ($target === null) unset($saved->deploymentProfile);
            $rules[$index] = $saved;
            return self::withRules($settings, $scheduler, $rules);
        }
        $rules[] = (object) $rule;
        return self::withRules($settings, $scheduler, $rules);
    }

    private static function withRules(\stdClass $settings, \stdClass $scheduler, array $rules): \stdClass
    {
        $updated = clone $settings;
        $updated->scheduler = clone $scheduler;
        $updated->scheduler->rules = $rules;
        return $updated;
    }

    private static function invalid(string $message): \WP_Error
    {
        return new \WP_Error('publisher_configuration_invalid', $message, array('status' => 400));
    }
}
