import { Code, Drawer, List, Stack, Text, Title } from "@mantine/core";
import { useEffect, useRef } from "react";
import { __ } from "@wordpress/i18n";
import "./doc-sidebar.css";

const TEXT_DOMAIN = "smartcloud-static-publisher";

const pages = {
  general: (
    <>
      <Title order={2}>
        <span className="highlightable">
          {__("Static Publisher Settings", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "This sidebar explains what each major setting does on this admin screen. Click an info icon next to a field to jump here.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="shell-runtime-overview">
        <span className="highlightable">
          {__("Shell Runtime Overview", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "WordPress only queues jobs. Crawling and deployment are executed by the Node.js exporter from shell/CLI, not from PHP runtime.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "This enables rendered page export workflows while keeping admin-side execution review-safe.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs" fw={600}>
        {__("Quick server setup:", TEXT_DOMAIN)}
      </Text>
      <List size="sm" spacing="xs" withPadding mt="xs">
        <List.Item>
          {__(
            "Install Node.js and Playwright Chromium under the OS user that runs the external queue-runner.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          {__(
            "Put queue-runner cron into that user's crontab. WordPress/PHP only writes queue files and reads heartbeat status.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          <Code>
            * * * * * publisher-exporter queue-runner --runtime-dir /.../runtime
            --max-jobs 1
          </Code>
        </List.Item>
        <List.Item>
          {__(
            "On Windows or LocalWP, run queue-runner manually from PowerShell or use Windows Task Scheduler with a repeating 1-minute trigger instead of cron.",
            TEXT_DOMAIN,
          )}
        </List.Item>
      </List>
      <Text mt="xs" fw={600}>
        {__("No shell access on the WordPress host:", TEXT_DOMAIN)}
      </Text>
      <List size="sm" spacing="xs" withPadding mt="xs">
        <List.Item>
          {__(
            "Use Download config next to the queued job, extract publisherConfig into a local publisher.config.json, then run the provided manualExecution.commands.jobPosix or jobPowerShell command from your own shell or CI.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          {__(
            "This is an out-of-band replay of the same job instructions. It does not automatically mark the WordPress queue item as completed.",
            TEXT_DOMAIN,
          )}
        </List.Item>
      </List>
      <Text mt="xs" size="sm">
        {__("Full docs and setup examples:", TEXT_DOMAIN)}{" "}
        <a
          href="https://github.com/smartcloudsol/static-publisher"
          target="_blank"
          rel="noreferrer"
        >
          https://github.com/smartcloudsol/static-publisher
        </a>
      </Text>

      <Title order={3} mt="md" id="source-origin">
        <span className="highlightable">
          {__("Source Origin", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Source origin is read-only and comes from WordPress Site Address URL on the server side. This keeps crawler origin consistent with the active site configuration.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="deployment-targets">
        <span className="highlightable">
          {__("Deployment Targets", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "The base target defines where the normal deploy goes: target origin, S3 bucket/prefix, region, optional local AWS credential profile, sync mode, and CloudFront invalidation settings.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "Extra Deployment Targets are configured separately under Pro Features and reuse the same crawl artifact by overriding selected deploy-time settings for staging, production, or client-specific destinations.",
          TEXT_DOMAIN,
        )}
      </Text>
      <List size="sm" spacing="xs" withPadding mt="xs">
        <List.Item>
          {__(
            "The base target is stored in the local Static Publisher configuration and remains the fallback when no extra target is selected.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          {__(
            "Named Extra Deployment Targets are for alternate buckets, domains, and invalidation settings without re-crawling.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          {__(
            "If an Extra Deployment Target changes target origin, the base crawl should use absolute URL rewrite mode so deploy-time replacement stays safe.",
            TEXT_DOMAIN,
          )}
        </List.Item>
      </List>

      <Title order={3} mt="md" id="extra-replacements">
        <span className="highlightable">
          {__("Extra Replacements", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Use key-value replacement pairs only for custom cases that are not already covered by the normal target-origin rewrite.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "Standard origin rewrite already covers common escaped JSON URL forms as well, including typical Elementor or Yoast JSON/JSON-LD payloads. Use this field only when you need additional non-standard string replacements.",
          TEXT_DOMAIN,
        )}
      </Text>
      <List size="sm" spacing="xs" withPadding mt="xs">
        <List.Item>
          <strong>{__("From", TEXT_DOMAIN)}:</strong>{" "}
          {__("original string or URL to match", TEXT_DOMAIN)}
        </List.Item>
        <List.Item>
          <strong>{__("To", TEXT_DOMAIN)}:</strong>{" "}
          {__("replacement value written to export files", TEXT_DOMAIN)}
        </List.Item>
      </List>

      <Title order={3} mt="md" id="site-wide-change-tokens">
        <span className="highlightable">
          {__("Site-wide Change Tokens", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Static Publisher already tracks posts, archives, menus, block templates, theme files, and supported builder dependencies. Add only site-wide inputs that those built-in rules cannot see.",
          TEXT_DOMAIN,
        )}
      </Text>
      <List size="sm" spacing="xs" withPadding mt="xs">
        <List.Item>
          {__(
            "Watched option names are exact WordPress option keys. Only a stable hash of each value enters the token; values are never returned by the API or written to crawl logs.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          {__(
            "Watched action hooks should be stable save, activate, deactivate, delete, or restore events published by the owning plugin. Each request increments the site revision at most once.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          {__(
            "Do not add request lifecycle hooks such as init, wp, template_redirect, shutdown, rest_api_init, or admin_init. They would invalidate every page continuously and are rejected when saving.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          {__(
            "Invalidate all page tokens is an explicit escape hatch for a site-wide change that has no stable option or action. It does not start a publish job.",
            TEXT_DOMAIN,
          )}
        </List.Item>
      </List>

      <Title order={3} mt="md" id="watched-wordpress-options">
        <span className="highlightable">
          {__("Watched WordPress Options", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Use one exact option name per line. Missing and false-valued options are distinguished, so creation, update, and deletion all affect page tokens.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="watched-wordpress-actions">
        <span className="highlightable">
          {__("Watched WordPress Actions", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Use documented hooks from the plugin that owns the data. Hook names may contain letters, digits, underscores, dots, colons, slashes, and hyphens. Configuration changes take effect on the next WordPress request.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="page-cache-purge">
        <span className="highlightable">
          {__("Page-cache Purge", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "When enabled, crawl-like jobs call the authenticated page-cache provider immediately before discovery. The job stops before changing export output unless the provider confirms a complete purge. The Static Publisher is cache-plugin agnostic; the server must install an adapter for its cache layer.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "A full purge protects export freshness but means each unique URL is a cache miss on its first crawl request. The request then repopulates that page for later visitors or retries. Deploy-only and CDN-invalidation-only jobs do not touch the WordPress page cache.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="post-crawl-copy-map">
        <span className="highlightable">
          {__("Post-Crawl Copy Map", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Copies external files/folders into the export tree after crawl runs, including incremental crawl/publish. Key is a filesystem path, value is URL path prefix under export root. Single-URL and retry-timeouts runs skip this step.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "Directory source: full directory contents are copied. File source: file is copied to the exact target path, or under target directory if value ends with '/'.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "Source keys can also use @storage-root, @runtime, or @wp-root aliases. @storage-root resolves to the shared wp-content/uploads/smartcloud-static-publisher root, @runtime resolves to its runtime subdirectory, and @wp-root resolves from STATIC_PUBLISHER_WP_ROOT on the crawler host.",
          TEXT_DOMAIN,
        )}
      </Text>
      <List size="sm" spacing="xs" withPadding mt="xs">
        <List.Item>
          <Code>@wp-root/wp-content/uploads/wpsuite-static/</Code>
          {" -> "}
          <Code>/wpsuite/wp-content/uploads/wpsuite-static/</Code>
        </List.Item>
        <List.Item>
          <Code>@storage-root/export-assets/</Code>
          {" -> "}
          <Code>/static/export-assets/</Code>
        </List.Item>
      </List>

      <Title order={3} mt="md" id="scheduler">
        <span className="highlightable">{__("Scheduler", TEXT_DOMAIN)}</span>
      </Title>
      <Text>
        {__(
          "Scheduler can auto-enqueue queue jobs when publisher-exporter queue-runner is started by cron or another external scheduler.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "In the admin UI, Scheduler Settings and Extra Deployment Targets are separate Pro screens loaded from the linked WPSuite site config. The local WordPress config keeps only the base target settings plus any selected target override.",
          TEXT_DOMAIN,
        )}
      </Text>
      <List size="sm" spacing="xs" withPadding mt="xs">
        <List.Item>
          {__(
            "Each rule needs id, command, and intervalMinutes. Supported commands are publish, crawl, deploy, invalidate, retry-timeouts, and single URL export.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          {__(
            "Scheduler only enqueues work into runtime/queue.json. It does not replace the external queue-runner cron/systemd timer/Task Scheduler tick, and WordPress WP-Cron is not the default executor.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          {__(
            "The timezone field is currently stored for operations context. Interval execution is based on elapsed minute buckets checked on each queue-runner tick.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          {__(
            "If an equivalent queued or running job already exists for the same command, crawl mode, deployment profile, and URL, that rule is skipped for the current interval bucket to avoid duplicate work.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          {__(
            "For local Windows setups, Windows Task Scheduler can provide the same per-minute queue-runner tick that Linux cron provides on servers.",
            TEXT_DOMAIN,
          )}
        </List.Item>
      </List>

      <Title order={3} mt="md" id="job-crawl-mode">
        <span className="highlightable">{__("Crawl Mode", TEXT_DOMAIN)}</span>
      </Title>
      <Text>
        {__(
          "Crawl mode applies to manual and scheduled publish/crawl jobs. It controls whether the exporter renders everything again or tries to reuse unchanged pages.",
          TEXT_DOMAIN,
        )}
      </Text>
      <List size="sm" spacing="xs" withPadding mt="xs">
        <List.Item>
          <Code>full</Code>:{" "}
          {__("render all discovered pages again.", TEXT_DOMAIN)}
        </List.Item>
        <List.Item>
          <Code>incremental</Code>:{" "}
          {__(
            "keep prior output, skip unchanged pages when change tokens or sitemap metadata say they are unchanged, and fall back to normal rendering when they cannot prove that safely.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          {__(
            "Incremental mode is selectable only for publish and crawl commands.",
            TEXT_DOMAIN,
          )}
        </List.Item>
        <List.Item>
          {__(
            "If no active WPSuite subscription is connected, the exporter logs a warning and falls back to a full crawl for that job.",
            TEXT_DOMAIN,
          )}
        </List.Item>
      </List>

      <Title order={3} mt="md" id="deploy-diff">
        <span className="highlightable">
          {__("Deploy Diff Summary", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "After SDK deploy phases, exporter writes a deploy-diff summary to runtime. Admin displays uploaded, skipped, failed and deleted counts for quick verification.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "Because deploy is SDK-driven, this summary reflects uploaded, skipped, failed, and deleted object counts from the actual deploy run.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="audit-logs">
        <span className="highlightable">{__("Audit Logs", TEXT_DOMAIN)}</span>
      </Title>
      <Text>
        {__(
          "Audit Logs is part of the main Static Publisher navigation and is available without WPSuite subscription gating.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "Finished and stopped runs can expose archived job artifacts for download directly from this screen.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="target-origin">
        <span className="highlightable">
          {__("Target Origin", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "For the base target this is the primary public origin written into exported files. Extra Deployment Targets can override it during deploy-time rewriting. Use '.' for relative output workflows.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          'Sites without an active WPSuite subscription also receive a small generator meta tag in exported HTML pages: <meta name="generator" content="WPSuite.io Static Publisher" />. Subscriber exports skip this tag.',
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="url-rewrite-mode">
        <span className="highlightable">
          {__("URL Rewrite Mode", TEXT_DOMAIN)}
        </span>
      </Title>
      <List size="sm" spacing="xs" withPadding mt="xs">
        <List.Item>
          <Code>absolute</Code>: {__("writes full URLs", TEXT_DOMAIN)}
        </List.Item>
        <List.Item>
          <Code>root-relative</Code>:{" "}
          {__("writes /path style URLs", TEXT_DOMAIN)}
        </List.Item>
        <List.Item>
          <Code>relative</Code>: {__("writes file-relative URLs", TEXT_DOMAIN)}
        </List.Item>
      </List>

      <Title order={3} mt="md" id="ignore-https-errors">
        <span className="highlightable">
          {__("Ignore HTTPS Errors", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Allows crawling origins with self-signed or invalid TLS certificates. Keep disabled on production-grade public origins.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="output-dir">
        <span className="highlightable">
          {__("Output Directory", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Storage-relative folder where generated export files are written.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="log-dir">
        <span className="highlightable">
          {__("Log Directory", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Storage-relative folder where crawl/deploy/invalidate JSONL and report files are written.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="log-level">
        <span className="highlightable">{__("Log Level", TEXT_DOMAIN)}</span>
      </Title>
      <Text>
        {__(
          "Controls exporter verbosity across crawl, deploy and invalidate phases.",
          TEXT_DOMAIN,
        )}
      </Text>
      <List size="sm" spacing="xs" withPadding mt="xs">
        <List.Item>
          <strong>error:</strong> {__("only failures", TEXT_DOMAIN)}
        </List.Item>
        <List.Item>
          <strong>warn:</strong> {__("failures and warnings", TEXT_DOMAIN)}
        </List.Item>
        <List.Item>
          <strong>info:</strong>{" "}
          {__("phase progress and key milestones (recommended)", TEXT_DOMAIN)}
        </List.Item>
        <List.Item>
          <strong>debug:</strong>{" "}
          {__("full detailed progress, individual operations", TEXT_DOMAIN)}
        </List.Item>
      </List>

      <Title order={3} mt="md" id="s3-sync-mode">
        <span className="highlightable">{__("S3 Sync Mode", TEXT_DOMAIN)}</span>
      </Title>
      <Text>
        {__(
          "Defines whether deploy keeps bucket content strictly in sync with local output, or only uploads changed/new files.",
          TEXT_DOMAIN,
        )}
      </Text>
      <List size="sm" spacing="xs" withPadding mt="xs">
        <List.Item>
          <Code>sdk-upload-delete</Code>:{" "}
          {__("upload files, then delete stale S3 keys", TEXT_DOMAIN)}
        </List.Item>
        <List.Item>
          <Code>sdk-upload-only</Code>:{" "}
          {__("upload files, never delete stale keys", TEXT_DOMAIN)}
        </List.Item>
      </List>

      <Title order={3} mt="md" id="lambda-delegation-enabled">
        <span className="highlightable">
          {__("Delegate Processing to Lambda", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Delegates Playwright rendering, asset retrieval and text discovery, final rewrite, and S3 deployment to Lambda workers. Rendered pages and assets stay in the S3 workspace through rewrite and deployment; the coordinator keeps only URL queues, policy decisions, compact manifests, retries, logs, and terminal job state.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "Before enabling delegation, install a current CDK-generated remote-workers.json containing render, asset, rewrite, and deploy workers, then verify all workers and deployment targets. A delegated phase fails explicitly if its worker or result is unavailable; it never falls back silently to local execution.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="processing-concurrency">
        <span className="highlightable">
          {__("Processing Concurrency", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Sets the local page-render, asset-download, and final rewrite worker counts. When Lambda delegation is enabled, the same value is the coordinator's requested fan-out for each delegated render, asset, rewrite, or deploy phase.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "This is not an account-wide Lambda concurrency limit. Function reserved concurrency, regional quotas, other sites, available batches, and downstream capacity can lower the effective parallelism. Lambda batch sizes and retry limits remain internal compatibility settings rather than normal UI controls.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="max-pages">
        <span className="highlightable">{__("Max Pages", TEXT_DOMAIN)}</span>
      </Title>
      <Text>
        {__(
          "Optional hard cap for rendered pages in one crawl run. Use 0 for unlimited.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="seed-paths">
        <span className="highlightable">{__("Seed Paths", TEXT_DOMAIN)}</span>
      </Title>
      <Text>
        {__(
          "Initial URLs enqueued before and alongside sitemap discovery. Good place for robots.txt, llms.txt, and critical pages.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="generated-404-request-path">
        <span className="highlightable">
          {__("Generated 404 Request Path", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Optional source path that should return HTTP 404 while still rendering your theme's not-found page. The exporter captures that rendered HTML into the matching static output path and skips link discovery from it.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="sitemap-paths">
        <span className="highlightable">
          {__("Sitemap Paths", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__("Sitemap endpoints used for recursive URL discovery.", TEXT_DOMAIN)}
      </Text>

      <Title order={3} mt="md" id="allowed-asset-hosts">
        <span className="highlightable">
          {__("Allowed Asset Hosts", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Additional hostnames allowed for asset downloads besides source/target host.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="asset-include-prefixes">
        <span className="highlightable">
          {__("Asset Include Prefixes", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Only assets matching these path rules are downloaded. Plain entries use prefix matching; start a line with 're:' to use a JavaScript regular expression against the pathname.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="unhashed-asset-prefixes">
        <span className="highlightable">
          {__("Unhashed Asset Prefixes", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Assets under these prefixes keep original filenames even when query-string cache busters exist.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="no-js-render-prefixes">
        <span className="highlightable">
          {__("No-JS Render Prefixes", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Pages matching these path rules are rendered with JavaScript disabled. Plain entries use prefix matching; start a line with 're:' to use a JavaScript regular expression against the pathname.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="blocked-path-prefixes">
        <span className="highlightable">
          {__("Blocked Path Prefixes", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Page URLs matching these path rules are excluded from crawl queue. Plain entries use prefix matching; start a line with 're:' to use a JavaScript regular expression against the pathname.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="blocked-query-fragments">
        <span className="highlightable">
          {__("Blocked Query Fragments", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Any URL containing these query fragments is skipped during crawl discovery.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "Use this list for plugin- or environment-specific preview/editor query markers that should never enter the crawl queue. Common examples include page-builder previews such as 'elementor-preview' and multilingual editor previews such as 'trp-edit-translation'.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "This matters because exported page output paths ignore query strings, so a preview URL can overwrite the canonical output for the same page path if it is allowed into discovery.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="s3-bucket">
        <span className="highlightable">{__("S3 Bucket", TEXT_DOMAIN)}</span>
      </Title>
      <Text>
        {__(
          "Destination bucket for base deploy operations. Extra Deployment Targets can override it for alternate destinations.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="s3-prefix">
        <span className="highlightable">{__("S3 Prefix", TEXT_DOMAIN)}</span>
      </Title>
      <Text>
        {__(
          "Destination key prefix inside the bucket for the base target. Extra Deployment Targets may point to a different path.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="aws-region">
        <span className="highlightable">{__("AWS Region", TEXT_DOMAIN)}</span>
      </Title>
      <Text>
        {__(
          "AWS region used by SDK and CLI operations for the active deploy target. Extra Deployment Targets can override it if the alternate bucket lives elsewhere.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="aws-profile">
        <span className="highlightable">
          {__("AWS Credential Profile", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Optional named profile from the exporter host's AWS shared config. The local exporter uses it for S3 deploy and CloudFront invalidation; leave it empty to use environment credentials, the host instance role, or the ambient default chain.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "The setting stores only the profile name, never access keys. One-time credentials supplied with a queued job take precedence. A delegated Lambda deploy ignores this target profile and uses its worker execution role or a CDK-configured cross-account target role. The installed remote-workers.json may independently name a host profile for reaching a worker stack in another account.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="cloudfront-distribution-id">
        <span className="highlightable">
          {__("CloudFront Distribution ID", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Distribution ID used by invalidate command after deploy for the active target. Extra Deployment Targets can point invalidate to a different CDN.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="invalidation-paths">
        <span className="highlightable">
          {__("Invalidation Paths", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "CloudFront paths to invalidate after deploy. Base target and Extra Deployment Targets can each use their own invalidation path list. Typical value is /*.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="job-command">
        <span className="highlightable">{__("Job Command", TEXT_DOMAIN)}</span>
      </Title>
      <Text>
        {__(
          "Select which command the queue runner should execute: crawl, deploy, invalidate, publish, content-sync, retry-timeouts, or single URL export.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="job-config-rebuild">{__("Restart an interrupted configuration rebuild", TEXT_DOMAIN)}</Title>
      <Text>{__("Restart full publish abandons the interrupted partial rebuild while retaining its backup. It queues a fresh full crawl and publish using the latest saved settings; unsaved edits are not saved. Deployment remains blocked until the full publish succeeds. No manual SSH or S3 deletion is needed.", TEXT_DOMAIN)}</Text>
      <Text mt="xs">{__("Recovery applies only to the current backend profile and binding. Stop active jobs and clear the queue first if requested by the status. The exporter must advertise the config-rebuild-restart-v1 heartbeat capability. The fresh full run requires maxPages 0 and the full Lambda configuration. Other profiles and their rebuild safeguards are unaffected.", TEXT_DOMAIN)}</Text>

      <Title order={3} mt="md" id="job-refresh-assets">
        <span className="highlightable">
          {__("Download assets again for this job", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Available for selected-URL and retry-timeouts jobs in both the Publish site dialog and the detailed job controls. It is off by default and applies only to the job you queue; changing the task resets the checkbox.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "With this option off, the exporter reuses previously completed assets that are still available. New, missing, empty or unfinished assets are downloaded. Site configuration and licence assets that require a fresh capture remain fresh. The rendering browser may still request source resources it needs.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "Enable it when source CSS, JavaScript, images or other assets changed and must be downloaded again during a targeted repair. It does not follow additional pages: URL jobs stay on the supplied URL and retry jobs stay on their initial failure list. Use a normal full or incremental publish for wider page discovery.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "Requires exporter 1.2.5 or newer on the queue-runner host. The equivalent CLI option is --refresh-assets. Multiple completed URL jobs can be followed by one deploy; retry and URL jobs do not deploy automatically.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="job-deployment-profile">
        <span className="highlightable">
          {__("Job Deployment Profile", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Used by publish, deploy, invalidate, and content-sync jobs when you want to target a named Extra Deployment Target instead of the base target. Leave it empty to use the base target settings.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "This selector does not create a new crawl snapshot. It references Extra Deployment Targets saved through the linked WPSuite site config, while the local runtime or downloaded config only keeps the selected target override id.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="job-content-sync-rule">
        <span className="highlightable">
          {__("Content-sync Rule", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Required for a standard content-sync job. Select the exact enabled scheduler rule for the chosen deployment target. The rule must have a ready baseline from a successful normal publish.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="job-url-path">
        <span className="highlightable">{__("Job URL List", TEXT_DOMAIN)}</span>
      </Title>
      <Text>
        {__(
          "Used only for the url command. Enter one full URL or source-relative path per line. Blank lines and exact duplicates are ignored. The list is processed in one crawl job and produces one deploy plan; run deploy afterwards when the prepared output is ready.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "The list appears in a separate full-width row below the detailed job controls, and in the Publish site dialog. Up to 500 unique URLs and 64 KiB of combined URL text are accepted. Source scope and normal crawler URL policies still apply; this job does not follow discovered pages.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "Completed assets are reused unless Download assets again for this job is enabled. New or missing assets are still captured. Requires exporter 1.2.5 or newer on the queue-runner host; the crawler already supports multiple --url arguments, but the runner must expand the queued list into those arguments.",
          TEXT_DOMAIN,
        )}
      </Text>

      <Title order={3} mt="md" id="aws-credentials-mode">
        <span className="highlightable">
          {__("AWS Credentials Mode", TEXT_DOMAIN)}
        </span>
      </Title>
      <Text>
        {__(
          "Shell mode uses the active target's configured AWS credential profile when present, otherwise ambient credentials (SSO/session/env/instance role). Temp mode allows one-time credentials per queued job and takes precedence over the named profile.",
          TEXT_DOMAIN,
        )}
      </Text>
      <Text mt="xs">
        {__(
          "Use shell mode in production whenever possible. Temp credentials are intended for short-lived/manual runs.",
          TEXT_DOMAIN,
        )}
      </Text>
    </>
  ),
} as const;

interface DocSidebarProps {
  opened: boolean;
  close: () => void;
  page: keyof typeof pages;
  scrollToId: string;
}

export default function DocSidebar({
  opened,
  close,
  page,
  scrollToId,
}: DocSidebarProps) {
  const highlightTimeoutRef = useRef<ReturnType<typeof setTimeout> | null>(
    null,
  );
  const scrollHighlightTimeoutRef = useRef<ReturnType<
    typeof setTimeout
  > | null>(null);

  useEffect(() => {
    if (scrollHighlightTimeoutRef.current) {
      clearTimeout(scrollHighlightTimeoutRef.current);
      scrollHighlightTimeoutRef.current = null;
    }
    if (highlightTimeoutRef.current) {
      clearTimeout(highlightTimeoutRef.current);
      highlightTimeoutRef.current = null;
    }

    document
      .querySelectorAll(".highlighted-doc-item")
      .forEach((el) => el.classList.remove("highlighted-doc-item"));

    if (!opened || !scrollToId) {
      return;
    }

    scrollHighlightTimeoutRef.current = setTimeout(() => {
      const targetElement = document.getElementById(scrollToId);

      if (!targetElement) {
        scrollHighlightTimeoutRef.current = null;
        return;
      }

      targetElement.scrollIntoView({
        behavior: "smooth",
        block: "center",
      });

      const highlightableEl = targetElement.querySelector(".highlightable");

      if (highlightableEl) {
        highlightableEl.classList.add("highlighted-doc-item");

        highlightTimeoutRef.current = setTimeout(() => {
          highlightableEl.classList.remove("highlighted-doc-item");
          highlightTimeoutRef.current = null;
        }, 2000);
      }

      scrollHighlightTimeoutRef.current = null;
    }, 0);

    return () => {
      if (scrollHighlightTimeoutRef.current) {
        clearTimeout(scrollHighlightTimeoutRef.current);
        scrollHighlightTimeoutRef.current = null;
      }
      if (highlightTimeoutRef.current) {
        clearTimeout(highlightTimeoutRef.current);
        highlightTimeoutRef.current = null;
      }
      document
        .querySelectorAll(".highlighted-doc-item")
        .forEach((el) => el.classList.remove("highlighted-doc-item"));
    };
  }, [opened, scrollToId]);

  return (
    <Drawer
      classNames={{ content: "wpsuite-doc-sidebar" }}
      opened={opened}
      onClose={close}
      title={__("Static Publisher Documentation", TEXT_DOMAIN)}
      position="right"
      size="xl"
      zIndex={999999}
    >
      <Stack gap="md">{pages[page]}</Stack>
    </Drawer>
  );
}
