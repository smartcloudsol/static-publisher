=== SmartCloud Static Publisher ===
Contributors: smartcloud
Tags: static site, playwright, s3, cloudfront, export
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.2.27
License: MIT
License URI: https://mit-license.org/
Text Domain: smartcloud-static-publisher

Reliable static export for WordPress with sitemap-based crawl, browser rendering, asset capture, and S3 + CloudFront deployment.

== Description ==

Static Publisher is a WordPress plugin + Node.js exporter workflow for deterministic static publishing.

Static Publisher is part of the WP Suite product family by Smart Cloud Solutions, Inc. WP Suite keeps WordPress as the CMS and editing layer, while optional connected features can extend selected workflows into modular AWS-backed services for identity, AI, APIs, workflows, protected routes, and static delivery. The free Static Publisher features described here do not require a WP Suite account, subscription, or WP Suite-managed AWS backend; you control any AWS credentials and target infrastructure you configure for publishing.

Project repository and extended documentation:
https://github.com/smartcloudsol/static-publisher

It is designed for setups where WordPress is the editor/origin and production is served from static hosting (for example S3 + CloudFront).

The plugin provides:

* Admin UI for export configuration
* Runtime config generation in uploads
* Job queueing (publish, crawl, deploy, invalidate, retry-timeouts, selected URL lists, targeted content sync)
* Run status and log viewing

The Node.js exporter provides:

* Sitemap-based discovery with ordered Yoast, WordPress core, and conventional fallbacks
* Playwright rendering for JS-heavy pages
* Asset capture from browser requests, parsed sources, and open Shadow DOM trees
* Separate concurrency for page rendering, asset downloads, and final rewrite
* URL rewriting modes (absolute, root-relative, relative)
* Resumable targeted content sync with archive, sitemap, and tombstone reconciliation
* S3 upload and CloudFront invalidation
* Detailed logging for crawl, deploy, and invalidate

This plugin does not execute shell commands directly from PHP.
Instead, it writes queue/config runtime files that an external Node runner executes.

This shell-first design is intentional: rendered frontend pages can be exported by Playwright/Node while WordPress/PHP remains focused on queueing and configuration.

This plugin is not affiliated with or endorsed by Amazon Web Services or the WordPress Foundation. All trademarks are property of their respective owners.

== Usage Notice ==

SmartCloud Static Publisher does not require an external SaaS account to operate.

The plugin itself only manages configuration and queue state in WordPress.

Actual crawling and deployment are executed by your own Node runtime using this project’s exporter commands. This means:

* You control when and where exports run.
* You control AWS credentials and target infrastructure.
* WordPress/PHP does not proxy deployment traffic.
* The WordPress plugin ZIP does not bundle the Node.js exporter runtime; install `@smart-cloud/publisher-exporter` separately on the machine that processes queued jobs.

== Free and Premium Usage Notice ==

SmartCloud Static Publisher is fully functional in Free mode and does not require a WP Suite account, subscription, trial period, or paid service to perform its core static publishing workflow.

In Free mode, the plugin supports the complete static publishing flow:

* Configure source and target settings in WP Admin.
* Queue and run full `crawl`, `publish`, `deploy`, `invalidate`, `retry-timeouts`, and single-URL jobs.
* Export rendered WordPress pages using the separately installed Node.js exporter.
* Capture required assets discovered during browser rendering.
* Rewrite URLs according to the configured rewrite mode.
* Deploy exported files to the configured S3 bucket.
* Create CloudFront invalidations for the configured distribution.
* View current job status and standard run logs.

Free mode includes S3 deployment and CloudFront invalidation. These are not paid-only features.

Audit Logs is also part of the main Static Publisher navigation and is not gated behind a WP Suite subscription.

The plugin package itself manages WordPress-side configuration, queue state, runtime files, and status/log access. Actual crawling and deployment are executed by the separately installed `@smart-cloud/publisher-exporter` CLI on the user’s own server, workstation, CI runner, or other queue-runner host.

Optional WP Suite Pro features are not required for the plugin to work. They are additional workflow, convenience, and team/enterprise publishing features. Examples may include:

* Incremental crawl / incremental publish and targeted content sync for Professional or Agency subscriptions.
* Scheduled workflows and operational content-sync status.
* Extra Deployment Targets and Scheduler Settings backed by linked WP Suite site configuration.
* Additional team/workspace-oriented configuration features.

Extra Deployment Targets are selected by key at deploy time, while downloaded job configs keep only the base target plus an optional target override id.

These optional Pro features may be visible in the plugin interface as upgrade-only controls, but they are separate from the fully functional free static publishing workflow described above.

When no active WP Suite subscription is connected, SmartCloud Static Publisher remains usable for full static crawl/publish/deploy workflows. There is no time limit, export quota, forced trial expiry, or required payment for the core static publishing functionality.

== Installation ==

1. Upload the plugin ZIP (or install from the WordPress plugin repository).
2. Activate the plugin in WordPress.
3. Open WP Admin -> SmartCloud -> Static Publisher.
4. Configure source/target settings and queue an export job.
5. Run the Node exporter in your environment so queued jobs are processed.

Install `@smart-cloud/publisher-exporter` separately on the queue-runner host. The plugin package itself does not ship the Node runtime or npm dependencies.

Package docs: https://www.npmjs.com/package/@smart-cloud/publisher-exporter

Direct CLI invocation from cron is the recommended setup.

If you redirect cron stdout/stderr to a file, create that parent directory before enabling cron. Shell redirection will not create missing parent directories for you.

`sudo install -d -o <cron-user> -g <cron-user> -m 755 /path/to/wordpress/wp-content/uploads/smartcloud-static-publisher/logs`

Run one queued job manually on the runner host:

`publisher-exporter queue-runner --runtime-dir /path/to/wordpress/wp-content/uploads/smartcloud-static-publisher/runtime --max-jobs=1`

Same host Linux cron example:

`SHELL=/bin/bash`

`HOME=/home/<cron-user>`

`PATH=/home/<cron-user>/.nvm/versions/node/v24.15.0/bin:/usr/bin:/bin`

`PLAYWRIGHT_BROWSERS_PATH=/var/lib/playwright-browsers`

`RUNTIME_PATH=/path/to/wordpress/wp-content/uploads/smartcloud-static-publisher/runtime`

`LOG_PATH=/path/to/wordpress/wp-content/uploads/smartcloud-static-publisher/logs`

`* * * * * /usr/bin/flock -n /tmp/static-publisher.cron.lock publisher-exporter queue-runner --runtime-dir "$RUNTIME_PATH" --max-jobs 1 >> "$LOG_PATH/queue-runner-cron.log" 2>&1`

`17 3 * * * publisher-exporter prune-logs --runtime-dir "$RUNTIME_PATH" --older-than-days 30 >> "$LOG_PATH/prune-logs-cron.log" 2>&1`

If you want a stable launcher across Node upgrades under NVM, prefer a small `~/bin/publisher-exporter` wrapper over a plain symlink to `~/.nvm/versions/node/vX.Y.Z/bin/publisher-exporter`. A plain symlink to the versioned NVM path breaks after upgrades.

Separate hosts with shared mounted storage:

Keep `outputDir` and `logDir` storage-relative in admin, for example `export` and `logs`, then point the crawler host at its own local mount path of the shared publisher storage.

Example crawler-host cron:

`SHELL=/bin/bash`

`HOME=/home/<runner-user>`

`PATH=/home/<runner-user>/.nvm/versions/node/v24.15.0/bin:/usr/bin:/bin`

`PLAYWRIGHT_BROWSERS_PATH=/var/lib/playwright-browsers`

`RUNTIME_PATH=/mnt/site/runtime`

`LOG_PATH=/mnt/site/logs`

`* * * * * /usr/bin/flock -n /tmp/static-publisher.cron.lock publisher-exporter queue-runner --runtime-dir "$RUNTIME_PATH" --max-jobs 1 >> "$LOG_PATH/queue-runner-cron.log" 2>&1`

If `postCrawlCopyMap` also needs to see the WordPress tree from the crawler host, set `STATIC_PUBLISHER_WP_ROOT` (or `WPSUITE_STATIC_PUBLISHER_WP_ROOT`) on that host too.

Windows / LocalWP manual run example:

`$env:STATIC_PUBLISHER_RUNTIME_DIR='C:\Local Sites\my-site\app\public\wp-content\uploads\smartcloud-static-publisher\runtime'; npx @smart-cloud/publisher-exporter queue-runner --runtime-dir $env:STATIC_PUBLISHER_RUNTIME_DIR --max-jobs=1`

Windows / LocalWP scheduled run:

1. Create a PowerShell wrapper file, for example `C:\smartcloud-static-publisher\run-queue-runner.ps1`.
2. Put this into that file:

`$env:STATIC_PUBLISHER_RUNTIME_DIR='C:\Local Sites\my-site\app\public\wp-content\uploads\smartcloud-static-publisher\runtime'; & 'C:\Program Files\nodejs\npx.cmd' '@smart-cloud/publisher-exporter' 'queue-runner' '--runtime-dir' $env:STATIC_PUBLISHER_RUNTIME_DIR '--max-jobs' '1'; exit $LASTEXITCODE`

3. In Windows Task Scheduler create a task with a trigger that repeats every 1 minute indefinitely.
4. Use `powershell.exe` as Program/script and `-NoProfile -ExecutionPolicy Bypass -File "C:\smartcloud-static-publisher\run-queue-runner.ps1"` as Add arguments.

== Server Prerequisites (Node + Playwright) ==

The exporter requires both Node.js and Playwright browser binaries on the machine that executes queued jobs.

Recommended Node setup is NVM + latest LTS:

`curl -fsSL https://raw.githubusercontent.com/nvm-sh/nvm/v0.40.3/install.sh | bash`

`export NVM_DIR="$HOME/.nvm" && . "$NVM_DIR/nvm.sh" && nvm ls-remote --lts && nvm install --lts && nvm use --lts`

Install the standalone exporter CLI package and Chromium browser binary:

`npm install -g @smart-cloud/publisher-exporter && publisher-exporter install-browsers`

Important:

* If cron runs under the same OS user that installed Node and Playwright, NVM plus the default user-scoped Playwright cache is fine.
* If cron runs as a different or non-login service user such as `www-data`, prefer an explicit `HOME`, a `PATH` that already contains `publisher-exporter` and `node`, plus a shared `PLAYWRIGHT_BROWSERS_PATH`.
* In crontab, prefer absolute paths instead of relying on `$HOME` expansion inside the `PATH` value.
* `npx playwright install` is not a global install; browser binaries are user-scoped by default (usually under `~/.cache/ms-playwright`).
* If multiple users may run jobs, use `PLAYWRIGHT_BROWSERS_PATH` to point to a shared browser folder and grant proper permissions.
* If the shared browser directory lives under a protected system path, create it once with elevated privileges and make it writable by the same OS user that will run `publisher-exporter install-browsers`. The later cron job only needs read/execute access to that directory tree.
* For internal/self-signed TLS origins, enable `Allow self-signed TLS certificates during crawl` in the admin UI (config key: `ignoreHttpsErrors`).

If you prefer a shared browser cache for a non-login service user such as `www-data`, create the shared directory once, hand it to the job user, then install browsers from the CLI package without keeping the browser cache root-owned:

`sudo mkdir -p /var/lib/playwright-browsers && sudo chown "$USER":"$USER" /var/lib/playwright-browsers && PLAYWRIGHT_BROWSERS_PATH=/var/lib/playwright-browsers /usr/bin/npx @smart-cloud/publisher-exporter install-browsers`

== Run A Queued Job From Another Machine ==

If the WordPress host cannot run Node, Playwright, or cron, you can replay a queued job from your own shell or CI machine.

1. In the Job Queue panel click `Download config` next to the queued job and save the file as `queued-job.json`.
2. Extract the nested `publisherConfig` object to `publisher.config.json` using one of the commands already included in the downloaded file under `manualExecution.commands`.
3. Install `@smart-cloud/publisher-exporter` on that machine first.
4. Optionally edit `publisher.config.json` locally, for example to change `outputDir` to a writable local folder.
5. Run the exact command from `manualExecution.commands.jobPosix` or `manualExecution.commands.jobPowerShell`.
6. If you also want to deploy from your own machine, continue with the provided `deploySdk` and `invalidateSdk` commands from the same `manualExecution.commands` block.

Important:

* This is an out-of-band replay of the queued job and does not mark the WordPress queue item as completed automatically.
* If the original queued item should not run later on the server, remove or clean it up in WordPress after your manual replay.
* The WordPress plugin ZIP does not contain the exporter runtime. Install `@smart-cloud/publisher-exporter` separately on the machine that replays the downloaded job.

== Shared Runtime Across Two Hosts ==

SmartCloud Static Publisher can run with WordPress on one machine and the queue runner on another, as long as both machines point to the same shared `wp-content/uploads/smartcloud-static-publisher` storage.

Example:

* WordPress host sees the storage at `/var/www/site/wp-content/uploads/smartcloud-static-publisher`
* Queue runner host mounts the same storage at `/mnt/site`
* Queue runner uses `STATIC_PUBLISHER_RUNTIME_DIR='/mnt/site/runtime'`

Recommended rules for this setup:

* Keep `outputDir` and `logDir` storage-relative in admin, for example `export` and `logs`, not machine-specific absolute paths.
* Use `@storage-root` in `postCrawlCopyMap` when the source files are already inside the shared publisher storage.
* Use `@wp-root` only when the queue runner host can also access the WordPress tree, and set `STATIC_PUBLISHER_WP_ROOT` (or `WPSUITE_STATIC_PUBLISHER_WP_ROOT`) on that host.
* `@runtime` points to the shared runtime folder itself.

Example `postCrawlCopyMap` sources:

* `@storage-root/shared-assets/`
* `@wp-root/wp-content/uploads/smartcloud-static-publisher/`

If you inspect the raw `queue-runner-heartbeat.json`, the `runtimeDir` and `exporterDir` values reflect the queue runner host paths. That is expected and does not break WordPress-side queue state handling.

== Machine-readable resources ==

* Plugin manifest: https://wpsuite.io/.well-known/ai-plugin.json
* OpenAPI spec (backend): https://wpsuite.io/.well-known/openapi.yaml

== Frequently Asked Questions ==

= Does this plugin run crawling and deploy from PHP? =
No. For safety and reliability, PHP only stores config and queue instructions. The actual crawl/deploy is performed by the Node exporter.

= Does WordPress WP-Cron execute queued jobs automatically? =
Not by default. This plugin does not spawn Node.js from PHP.
Recommended production setup is system cron (or systemd timer) that runs `publisher-exporter queue-runner`.

= Do Scheduler Settings run jobs by themselves? =
No. Scheduler rules are evaluated only when the external `publisher-exporter queue-runner` process starts from cron, systemd timer, or Windows Task Scheduler.

Important details:
* Scheduler only adds matching jobs to `runtime/queue.json`; the same runner tick or a later tick then processes them through the normal queue.
* Recommended cadence is every 1 minute.
* Supported scheduled commands are `publish`, `crawl`, `deploy`, `invalidate`, `retry-timeouts`, `url`, and Professional/Agency-only `content-sync`.
* Content sync requires a successful normal publish baseline and processes only the configured post types, multisite scope, listings, archives, and sitemap surfaces.
* The scheduler timezone field is currently informational for operations context; interval matching is based on elapsed minute buckets checked at each runner start.
* If an equivalent queued or running job already exists for the same command, crawl mode, deployment profile, and URL, the rule is skipped for that interval bucket.

= Can this run on LocalWP / Windows too? =
Yes. Start `publisher-exporter queue-runner` or `npx @smart-cloud/publisher-exporter queue-runner` manually from PowerShell for one-off processing, or use Windows Task Scheduler with a repeating 1-minute trigger plus a small PowerShell wrapper. Linux production should use system cron.

= Can I download a queued job and run it from another machine? =
Yes. Use `Download config` next to the queued job, extract `publisherConfig` into `publisher.config.json`, then run the exact `manualExecution.commands.jobPosix` or `manualExecution.commands.jobPowerShell` command from the downloaded JSON. This replays the job outside WordPress and does not update queue state automatically.

= Can I choose deploy strategy for S3? =
Yes. Exporter config supports two SDK modes:
* `sdk-upload-delete`
* `sdk-upload-only`

= Is deploy progress logged? =
Yes. Deploy and invalidate now write detailed progress logs in addition to crawl logs. Use `logLevel` (`error`, `warn`, `info`, `debug`) to control verbosity.

= Does SDK deploy re-upload unchanged files every time? =
No. SDK deploy now skips unchanged files using S3 ETag + size fast checks, with checksum metadata fallback (`x-amz-meta-wpsuite-sha256`) when ETag is not decisive.

= How do Processing concurrency and Lambda delegation work? =
`Processing concurrency` sets the local page-render, asset-download, and final rewrite worker counts together. When `Delegate processing to Lambda` is enabled, the same value is also the coordinator's requested fan-out for each delegated page-render, asset-fetch, rewrite, or deploy phase.

With full delegation, rendered HTML and downloaded assets remain in the worker S3 workspace for Lambda rewrite and direct S3-to-S3 deployment; the coordinator does not download them for a second HTML scan or restage the completed export. It still owns the dynamic URL queues, safety and incremental decisions, compact manifests, retries, logs, invalidation, and terminal job state. The setting is not an account-wide Lambda concurrency limit: function reserved concurrency, regional quotas, other sites, available batches, and downstream capacity can reduce effective parallelism.

Existing installations that saved different legacy settings for individual phases keep those values until an administrator changes the corresponding common control. The Configuration screen shows a warning for that mixed legacy state. Render, rewrite, and deploy batch sizes are configurable independently. A render batch reuses one Chromium process for up to 20 sequential pages; rewrite and deploy support larger bounded batches because they do not load WordPress. Runtime progress advances after each completed batch. Asset downloads use protocol-bounded batches of 20 URLs. Retry counts remain internal compatibility settings.

= How should I use blocked query fragments? =
Use `blockedSearchFragments` for preview or editor query patterns that must never enter the crawl queue. The setting is empty by default. If your WordPress setup exposes plugin-specific preview URLs, add those fragments explicitly to your config. Typical examples include page-builder previews, WordPress Customizer preview parameters, multilingual editor preview flags, and similar per-plugin markers. This matters because exported page output paths ignore query strings, so a preview URL can overwrite the canonical output for the same page path.

= Why is there a generator meta tag in exported HTML? =
Sites without an active WP Suite subscription receive this tag in exported HTML pages:

`<meta name="generator" content="WPSuite.io Static Publisher" />`

The exporter adds it during HTML rewrite only once per file, so repeated rewrite/deploy passes do not duplicate it. Sites with an active WP Suite subscription do not receive this tag.

= Can I pass temporary AWS credentials from admin? =
Yes, for `publish`, `deploy`, and `invalidate` jobs.

Use the `Temp AWS creds` dialog in the Job Queue panel and provide:

* `AWS_ACCESS_KEY_ID`
* `AWS_SECRET_ACCESS_KEY`
* `AWS_SESSION_TOKEN` (optional)

These are attached to the queued job and injected by queue-runner only for that job process.

= Can deployment targets use different AWS accounts? =
Yes. The base target and each extra deployment target can select an optional named AWS credential profile. Local S3 deploy and CloudFront invalidation resolve that profile from the queue-runner user's standard AWS shared config. Only the profile name is stored in WordPress; do not store access keys in plugin settings. Temporary credentials attached to a queued job take precedence.

When S3 deploy is delegated to Lambda, the VM profile is not available inside Lambda. Configure that CDK target with an allowlisted cross-account role instead. The coordinator still uses the named profile for CloudFront invalidation when configured.

= Why use sitemap-based crawling? =
It avoids non-deterministic router crawling and gives controlled page discovery, including sitemap index recursion.

= Can I export only one URL? =
Yes. Queue the `url` command with a specific path.

= Does it support retries? =
Yes. Timeout retries are supported (`retry-timeouts`) without requiring a full rerun. They now look at the newest archived full `crawl` or `publish` job logs, not at the most recent unrelated root log files from a later `deploy` or single-URL run.

= Where are runtime and logs stored? =
Runtime state lives under `wp-content/uploads/smartcloud-static-publisher/runtime/`.
Exporter logs are written under `wp-content/uploads/smartcloud-static-publisher/<logDir>/`.
After each finished, failed, or stopped job, queue-runner also writes gzip-compressed per-file artifacts plus `job.json` into `wp-content/uploads/smartcloud-static-publisher/<logDir>/archive/<timestamp-command-jobId-status>/` together with the latest progress snapshot when available.
Audit Log rows for finished and stopped runs can download those archived artifacts from WordPress admin.
Use `publisher-exporter prune-logs --runtime-dir /path/to/wordpress/wp-content/uploads/smartcloud-static-publisher/runtime --older-than-days 30` from daily cron if you want automatic retention cleanup.

= Will it work with Elementor and lazy-loaded frontends? =
Yes. Export uses Playwright rendering, so runtime-loaded markup/assets can be captured.

= Where should Playwright browsers be installed when using cron? =
Install them for the same OS user that executes the queue-runner cron job.
If needed, set `PLAYWRIGHT_BROWSERS_PATH` to a shared location and ensure that cron user has access.

= Can crawl run against self-signed certificates? =
Yes. Enable `Allow self-signed TLS certificates during crawl` in admin.
This should only be used for trusted internal environments. Keep it disabled for strict certificate validation.

= How is the content journal retained and maintained? =

The default retention is 30 days. A daily WordPress task deletes expired events in batches of up to 500, with bounded follow-up tasks when needed. Active content-sync consumers retain events they have not acknowledged. Cleanup stops if any configured backend profile lacks fresh, verified discovery data. Historical consumer records without an active rule do not block cleanup. Install Exporter 1.2.17 or newer for the required snapshot support.

Open **Maintenance → Content journal cleanup** to review the configured retention period, expired and protected entries, and the next batch before confirming removal. Each confirmation removes at most the configured batch size (500 by default); review another batch if eligible entries remain. Deletion is permanent, and consumers older than retained history need a new verified full-publish baseline. On multisite, this shared-journal operation requires a network administrator. Manual cleanup does not require a WP Suite account or subscription. WordPress schedules daily cleanup automatically; use manual cleanup or a reliable server schedule when WordPress task execution is disabled or traffic is low.

For reliable server-side execution, run `wp static-publisher journal-prune --dry-run --days=30 --batch-size=500`, then use `--execute` to delete one eligible batch. Repeat while the report lists remaining eligible events. Retention days and batch size can also be configured with the `smartcloud_static_publisher_journal_retention_days` and `smartcloud_static_publisher_journal_retention_batch_size` site options or filters. Existing exporter `prune-logs` is separate and unchanged.

A connected backend profile whose Publisher runtime has not been initialized can be explicitly declared unused with `wp static-publisher journal-profile-unused --profile=development --dry-run`, followed by `--execute`. This requires the absence of runtime configuration, publishing history and queued work. Existing local draft settings are preserved and bound by their exact hash. The declaration applies only to that blog and backend binding/generation. Native settings changes or first runtime initialization revoke it; a future consumer still requires a verified full-publish baseline. Missing discovery data without this explicit declaration continues to block cleanup.

If a consumer's cursor is older than retained history, complete a new verified full publish to establish its baseline. Journal sequence and per-post release tracking survive cleanup. Physical disk compaction is never automatic: after successful cleanup, use `wp static-publisher journal-rebuild --execute --backup=/private/existing-directory/journal.jsonl` during a maintenance window. The existing backup directory must be private (0700), outside WordPress and uploads. The command creates a complete private backup before its one-time InnoDB rebuild and preserves the next journal sequence.

== Screenshots ==

1. Publishing jobs and runner status in the detailed admin.
2. Core export configuration and the publishing destination.
3. Base S3 deployment target and optional CloudFront invalidation settings.
4. The Publish dialog for selecting an available task and target.

== External Services ==

This plugin/workflow may integrate with the following external services, depending on configuration:

1. **Source WordPress origin and allowed asset hosts (required for crawl/export)**
   - **What it is & what it’s used for:**
     The configured source origin and allowed asset hosts are fetched during crawl/render to collect pages and assets for static export.
   - **What data is sent & when:**
     Standard HTTP(S) requests from the exporter to source pages/assets. Request data typically includes normal browser request metadata (URL, headers, cookies/session context if your source site requires it).
   - **Where it goes:**
     `sourceOrigin` and hostnames listed in `allowedAssetHosts`.

2. **Amazon S3 (optional; deploy command)**
   - **What it is & what it’s used for:**
     Object storage target for exported static files.
   - **What data is sent & when:**
     Exported HTML/assets plus object metadata (content type, cache-control) when `deploy` runs.
   - **Where it goes / API usage:**
     AWS S3 APIs via AWS SDK (`PutObject`, `ListObjectsV2`, `DeleteObjects`) to your configured bucket/region.
   - **Links:**
     - AWS Service Terms: https://aws.amazon.com/service-terms/
     - AWS Privacy: https://aws.amazon.com/privacy/

3. **Amazon CloudFront (optional; invalidate command)**
   - **What it is & what it’s used for:**
     CDN invalidation after deployment.
   - **What data is sent & when:**
     Invalidation path list and distribution identifier when `invalidate` runs.
   - **Where it goes / API usage:**
     AWS CloudFront API via AWS SDK (`CreateInvalidation`) for your configured distribution.
   - **Links:**
     - AWS Service Terms: https://aws.amazon.com/service-terms/
     - AWS Privacy: https://aws.amazon.com/privacy/

4. **WP Suite platform connection (optional; site/workspace linking & shared features)**
   - **When it applies:**
     When you use **WP Admin → SmartCloud → Connect your Site to WP Suite** to link this WordPress site to a WP Suite workspace, or to switch/disconnect later.
   - **What it’s used for:**
     Storing and retrieving Pro feature configuration (e.g., API/chatbot/feature settings) and enabling an admin-side preview experience so you can try Pro features in WP Admin before enabling them on the live site.
   - **What data may be sent:**
     Minimal account/session data required for authentication, and minimal site/workspace linking data required to associate a WordPress site with a workspace (e.g., site/workspace identifiers and the site’s URL/domain).
   - **Where it goes / how it’s called:**
     Secure HTTPS requests from the browser to WPSuite.io services (e.g. **wpsuite.io** and **api.wpsuite.io**).
   - **Links:**
     - WPSuite.io Privacy Policy: https://wpsuite.io/privacy-policy
     - WPSuite.io Terms of Use: https://wpsuite.io/terms-of-use

5. **Amazon Cognito (optional; authentication for WP Suite Hub and/or protected APIs)**
   - **When it applies:**
     - When using the **WP Suite Hub**, users authenticate (sign in / sign up) before creating/selecting a workspace and linking a site.
     - If a plugin is configured to access protected endpoints that rely on Cognito, authentication/token flows may also be used for those requests.
   - **What it’s used for:**
     User authentication and token-based authorization for subsequent API calls (e.g., to WPSuite.io APIs).
   - **Links:**
     - AWS Service Terms: https://aws.amazon.com/service-terms/
     - AWS Privacy: https://aws.amazon.com/privacy/

6. **Stripe (optional; subscription/purchase flow)**
   - **When it applies:** Only when the user opens the optional WP Suite subscription / purchase flow in the shared admin component.
   - **What it’s used for:** Displaying hosted pricing/subscription UI for optional paid features.
   - **What data may be sent:** Browser/session data required by Stripe to render the hosted purchase UI and process the purchase flow.
   - **Links:**
     - Terms: https://stripe.com/legal/consumer
     - Privacy: https://stripe.com/privacy

== Example IAM Role Profiles ==

Adjust values before use (`YOUR_BUCKET`, `YOUR_PREFIX`, `YOUR_ACCOUNT_ID`, `YOUR_DISTRIBUTION_ID`).

Command-to-profile mapping:

* `deploy` -> `deploy-only`
* `invalidate` -> `deploy+invalidate`
* `publish` -> `deploy+invalidate`

The optional AWS credential profile configured for the active deployment target selects which shared-config identity runs these local calls. It is unrelated to the CLI `--profile` argument shown elsewhere, which selects a Static Publisher deployment target.

`deploy-only` policy (S3 only):

`{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "ListOnlyTargetPrefix",
      "Effect": "Allow",
      "Action": ["s3:ListBucket"],
      "Resource": "arn:aws:s3:::YOUR_BUCKET",
      "Condition": {
        "StringLike": {
          "s3:prefix": ["YOUR_PREFIX/*"]
        }
      }
    },
    {
      "Sid": "RWOnlyTargetPrefixObjects",
      "Effect": "Allow",
      "Action": [
        "s3:GetObject",
        "s3:PutObject",
        "s3:DeleteObject",
        "s3:AbortMultipartUpload",
        "s3:ListBucketMultipartUploads",
        "s3:ListMultipartUploadParts"
      ],
      "Resource": "arn:aws:s3:::YOUR_BUCKET/YOUR_PREFIX/*"
    }
  ]
}`

`deploy+invalidate` policy (S3 + CloudFront invalidation):

`{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "ListOnlyTargetPrefix",
      "Effect": "Allow",
      "Action": ["s3:ListBucket"],
      "Resource": "arn:aws:s3:::YOUR_BUCKET",
      "Condition": {
        "StringLike": {
          "s3:prefix": ["YOUR_PREFIX/*"]
        }
      }
    },
    {
      "Sid": "RWOnlyTargetPrefixObjects",
      "Effect": "Allow",
      "Action": [
        "s3:GetObject",
        "s3:PutObject",
        "s3:DeleteObject",
        "s3:AbortMultipartUpload",
        "s3:ListBucketMultipartUploads",
        "s3:ListMultipartUploadParts"
      ],
      "Resource": "arn:aws:s3:::YOUR_BUCKET/YOUR_PREFIX/*"
    },
    {
      "Sid": "InvalidateSpecificDistribution",
      "Effect": "Allow",
      "Action": ["cloudfront:CreateInvalidation"],
      "Resource": "arn:aws:cloudfront::YOUR_ACCOUNT_ID:distribution/YOUR_DISTRIBUTION_ID"
    }
  ]
}`

== Trademark Notice ==

Amazon Web Services, AWS, Amazon S3, and Amazon CloudFront are trademarks of Amazon.com, Inc. or its affiliates.

SmartCloud Static Publisher is an independent project and is not affiliated with, sponsored by, or endorsed by Amazon Web Services or the WordPress Foundation.

== Source & Build ==

Public source code:
The project source is maintained by Smart Cloud Solutions, Inc.

Build and distribution:
SmartCloud Static Publisher is shipped to WordPress.org as a pre-built distribution.
Build steps and development notes are documented in the repository README.

== Changelog ==

= 1.2.27 =
* Update the shared sign-in components in WP Suite Hub 2.7.22.

= 1.2.26 =
* WP Suite Hub 2.7.21 checks the current workspace before opening subscription plans. If billing details cannot be loaded, you can retry safely without starting a second customer record.

= 1.2.25 =
* Update destination validation for managed preview publishing. Standard publishing settings are unchanged.

= 1.2.24 =
* Update the bundled WP Suite Hub to 2.7.20 with revised Admin MCP permissions and help.

= 1.2.23 =
* Update the shared WP Suite Hub with category controls for the Public Flow catalog.

= 1.2.22 =
* Update WP Suite Hub to 2.7.18 so Shared knowledge audiences works with an empty Commerce feature mapping.

= 1.2.21 =
* Update the bundled WP Suite Hub.

= 1.2.20 =
* Recheck publishing permissions when an MCP client lists targets, queues a job, or reads its status.

= 1.2.19 =
* Verify the Static Publisher administration interface on WordPress 7.2 RC4.

= 1.2.18 =
* Restart an interrupted configuration rebuild from publishing controls using the latest saved settings.
* Show recovery status for the current backend profile and require a fresh confirmation, an idle queue and a compatible exporter.
* Preserve rebuild backups and deployment protection until a new full rebuild succeeds. Requires Exporter 1.3.4 or newer for recovery.

= 1.2.17 =
* Add granular MCP permissions for settings and publishing jobs.

= 1.2.16 =
* Review and adopt a publishing destination recommended by a linked cloud deployment.
* Highlight pending deployment recommendations in the WP Suite overview and Tools menu.

= 1.2.15 =
* Update the shared WP Suite Hub with WordPress asset enqueueing and translatable validation messages.

= 1.2.14 =
* Update the shared WP Suite Hub to 2.7.14 for passkey MFA compatibility.

= 1.2.13 =

* Update the shared WP Suite Hub to 2.7.13.

= 1.2.12 =

* Update the shared WP Suite Hub.

= 1.2.11 =
* Updates the shared WP Suite Hub for more reliable passkey MFA status and preserves existing authenticator preferences. Republish your static site to apply the updated sign-in experience.

= 1.2.10 =
* Explain which configuration changes can use incremental publishing and which require a Full publish.
* Use Exporter 1.2.19 to add a generated 404 capture or append seed and sitemap paths without rebuilding unchanged output, when compatibility is verified.
* Report changed settings when a configuration needs a complete rebuild.

= 1.2.9 =
* Update the shared WP Suite Hub for authentication compatibility across installed WP Suite plugins.

= 1.2.8 =
* Update shared WP Suite Hub authentication compatibility and improve Hub ownership when WP Suite plugins are installed together.

= 1.2.7 =
* Add configurable 30-day content journal retention with bounded daily cleanup and WP-CLI support.
* Add manual journal cleanup under Maintenance, with a fresh preview and explicit confirmation before each bounded batch.
* Preserve active content-sync consumers, durable journal sequences and per-post release tracking during cleanup.
* Handle explicitly unused Publisher backend runtimes and revoke unused declarations on first initialization.
* Require a verified full-publish baseline when retained history is unavailable, and provide separate backup-first table maintenance.
* Improve WordPress compatibility and shared administration asset dependencies while preserving active publishing configuration.

= 1.2.6 =
* Export the current robots.txt even when pages and sitemaps do not link to it.
* Improve update tracking for shared licence, configuration and translation assets.

= 1.2.5 =
* Refresh compatible administration dependencies.
* Update the shared WP Suite Hub and its UI dependencies.

= 1.2.4 =
* Improve account connection reliability and recovery in WP Suite Hub.

= 1.2.3 =

* Improves publishing reliability and WP Suite profile handling.

= 1.2.2 =
* Export multiple selected URLs in one job using a separate multiline URL list, with blank-line and duplicate handling.
* Add an optional per-job asset refresh checkbox to single-URL and retry jobs in both publishing dialogs and detailed job controls.
* Keep the existing job input grid intact and document targeted asset reuse in the help sidebar.
* Validate the queued option and preserve it in downloaded POSIX and PowerShell commands. Requires exporter 1.2.5 or newer on the queue-runner host.

= 1.2.1 =
* Improve the shared WordPress admin backend selectors and clarify production and development connection setup.
* Bundle WP Suite Hub 2.7.1 with separate profile drafts, connection-field guidance and existing stale-tab safeguards.


= 1.2.0 =
* Keep profile publishing queues, runtime files and manifests separate, and validate independent publishing destinations.
* Capture job configuration and render context so later CMS profile changes cannot retarget queued work or its licence and configuration assets.
* Require a compatible exporter before profile initialization, check idle legacy work and fence the old scheduler safely.
* Preserve ordinary single-backend publishing; update Publisher Core to 1.1.13 and shared Hub to 2.7.0. External exporter installation remains a separate operation.

= 1.1.1 =
* Compatibility: Bundle shared Hub 2.6.1 with correctly scoped PHP translations and literal configuration-reset messages; preserve existing reset and ownership safeguards.
* PHP compatibility: Bind journal table identifiers, clarify translator placeholders, and preserve binary log cursors and atomic local runner-lock/reset behavior.
* Documentation: Keep concise upgrade notices and preserve full historical guidance in the release archive.

= 1.1.0 =
* Improve shared navigation alignment, connection details, inline help and setup field guidance.
* Fix publishing dialog and detailed settings initialization on the integrated product page.
* Keep publishing setup, status and detailed settings on one product page.
* Add a compact publishing dialog with task, target and inherited AWS profile information; honor Pro access and preserve saved configuration.
* Add shared product navigation and separate Platform Settings with reCAPTCHA, Styling and Translations tabs.
* Preserve existing admin links, permissions and compatibility with older plugin menus.

= 1.0.27 =
* Shared styling: Bundle WP Suite Hub 2.5.17 and the updated shared settings so administrators can list additional absolute or site-relative stylesheet URLs for supported frontend Shadow DOM components alongside the WP Suite Theme CSS.
* Dependencies: Refresh Publisher Core to 1.1.12, Publisher Admin to 1.0.14, and the separately installed publisher-exporter to 1.1.83 for the shared core contract.

= 1.0.26 =
* Deployment credentials: Let the base target and each subscription-backed deployment profile select an optional named AWS shared-config profile for local S3 deployment and CloudFront invalidation without storing access keys in WordPress.
* Cross-account deployment: Document the separation between host-side profiles and CDK-allowlisted Lambda target roles, including temporary-credential precedence and target-specific external IDs.
* Validation: Reject unsafe AWS profile names in WordPress, Publisher Core, and the exporter before constructing AWS clients.
* Dependencies: Update Publisher Core to 1.1.11, Publisher Admin to 1.0.13, and require @smart-cloud/publisher-exporter 1.1.81 for named profiles and delegated cross-account targets.

= 1.0.25 =
* Incremental publishing: Add generic site-wide change-token dependencies for exact WordPress options and stable plugin action hooks, plus a guarded manual all-page invalidation action.
* Privacy: Hash watched option values and custom dependency payloads inside WordPress; raw values are never returned by the token API or written to crawl logs.
* Source freshness: Add a cache-plugin-agnostic, authenticated purge-provider contract and stop crawl-like jobs before changing export output unless a configured provider confirms a complete site cache purge.
* Documentation: Explain safe dependency hooks, rejected request-lifecycle hooks, page-cache adapter requirements, job coverage, and first-request cache-miss behavior in the admin sidebar and developer guide.
* Dependencies: Requires @smart-cloud/publisher-exporter 1.1.74 when page-cache purge is enabled.

= 1.0.24 =
* Lambda rendering: Group pages into configurable batches so one warm Chromium process can render several URLs sequentially while preserving bounded Lambda fan-out and retrying only failed URLs.
* Processing controls: Put general concurrency first, show Lambda batch controls only while delegation is enabled, align paired inputs, and retain stepper-friendly editable blank states.
* Lambda progress: Read conditionally ordered DynamoDB worker heartbeats while long render, asset, rewrite, or deploy batches are still running.
* Output metadata: Prefer the origin response Content-Type, fall back to the file extension only when needed, preserve it through Lambda rewrite, and repair mismatched target metadata during deploy.
* Saved-page progress: Count successful S3 workspace saves and validated reused/checkpoint outputs once per output path, without counting failed requests or unrelated skips as saved pages.
* Dependencies: Use @smart-cloud/publisher-exporter 1.1.72 on every coordinator queue runner for corrected saved-page accounting. Tested Lambda workers running 1.1.71 may remain unchanged: their remote-worker bundle is byte-identical to 1.1.72. Live intra-batch progress still requires the updated worker stack/config.

= 1.0.23 =
* Processing controls: Replace separate local and Lambda phase controls with one Processing concurrency field and one Delegate processing to Lambda switch, while preserving mixed legacy settings until an administrator explicitly changes the common controls.
* Lambda data plane: Keep rendered HTML and fetched assets in the S3 workspace, discover their dependent URLs in workers, rewrite workspace objects in place, and deploy them S3-to-S3 without downloading and restaging the export through the coordinator.
* Dependencies: Requires the separately installed @smart-cloud/publisher-exporter 1.1.65 runtime and an updated CDK worker configuration containing the asset worker.

= 1.0.22 =
* Dependencies: Bundle WP Suite Hub 2.5.16 so translation-catalog changes enqueue the matching static content refresh.
* Standard jobs: Queue Professional/Agency content-sync work directly from the Jobs screen by selecting both the deployment target and exact enabled content-sync rule.
* WordPress Abilities: Add smartcloud-static-publisher/schedule-job plus Publisher-governed read-only target and content-sync rule discovery tools for Agent Composer MCP.
* Job status Ability: Return the actual job_id after scheduling and add smartcloud-static-publisher/get-job-status for queued position/jobs ahead, running state, completion time, and bounded redacted failure details.
* Authorization: In protected Composer modes, require Publisher for publish and content-sync while Contributor remains sufficient for crawl and deploy; Open mode remains backward compatible.
* Content-sync safety: Require an exact active baseline-ready rule and target pair, preserve its runner-owned rule and coalescing identity, and reject missing, mismatched, or duplicate rule identities.
* Dependencies: Requires the separately installed @smart-cloud/publisher-exporter 1.1.63 runtime for discovery snapshots and manual content-sync scheduling.

= 1.0.21 =
* Privacy inventory: Authenticated exporter jobs submit the privacy-minimal cookie observation artifact to installed Consent providers for manual classification.
* Targeted content sync: Add exact render and tombstone operations for plugin-owned public resources such as Content Relations JSON projections.
* Lambda workers: Delegate page rendering, text rewriting, and S3 deployment to independently configurable Lambda workers, with live phase progress in the WordPress admin.
* Lambda deploy visibility: Keep staging, target-copy, and deletion progress separate, and record every completed remote batch plus per-object debug results in the local deploy log.
* Runtime contract: Load the CDK-generated remote-workers.json, including allowlisted deployment targets, from the site's Static Publisher runtime directory without storing a host-specific path.
* Dependencies: Requires the separately installed @smart-cloud/publisher-exporter 1.1.62 runtime for these integrations.

= 1.0.20 =
* Release coordination: Expose a versioned, read-only content journal and verified release contract so optional consumers such as AI Kit can wait until a public static release covers a content change.
* Active target contract: Publisher Exporter 1.1.54 atomically reports the exact enabled content-sync rule and target consumers, preventing historical or removed targets from authorizing downstream delivery.
* Compatibility: Static publishing remains independent; the release contract adds no required dependency and does not change existing crawl, deploy, invalidation, or content-sync behavior.

= 1.0.19 =
* Sitemap discovery: Preserve administrator-defined root priority, add Yoast, WordPress core, and conventional fallback roots, and treat unavailable alternatives as optional while requiring every child sitemap declared by a resolved root.
* Targeted content sync: Record resolved sitemap roots in each deploy plan, verify and invalidate only roots that were actually published, and remove sitemap artifacts that no longer resolve.
* Incremental publishing: Discover assets from browser requests and open Shadow DOM trees, and defer deletion until an asset remains unreferenced for two consecutive complete incremental runs, preventing transient discovery gaps from removing shared component styles.
* Dependencies: Updated the separately installed @smart-cloud/publisher-exporter runtime to 1.1.52.

= 1.0.18 =
* Privacy inventory: The exporter can record privacy-safe cookie metadata discovered during crawls in a separate review artifact without storing cookie values, visited URLs, timestamps, sources, or inferred purposes.
* Dependencies: Bundled WP Suite Hub 2.5.15 with the Amplify preview.3 runtime that supplies the corrected Authenticator translations.

= 1.0.17 =
* Content sync: Finalize abandoned jobs after an exporter stops reporting, so queue state and operator feedback cannot remain stuck indefinitely.
* Dependencies: Updated Publisher Core to 1.1.10, Publisher Admin to 1.0.12, and the bundled WP Suite Hub to 2.5.14 with the shared site translation catalog.

= 1.0.16 =
* Dependencies: Refresh Publisher Core and WP Suite Core, WordPress packages, JOSE, Mantine, and build tooling while retaining React 18 compatibility; production dependency audits are clean.
* Content-sync archives: Let themes map captured and historical taxonomy changes to their public archive routes and query scopes, preserving old term membership and accurate empty-archive handling.

= 1.0.15 =
* Admin UI: Keep content-sync status cards, long consumer identifiers, baseline badges, and error messages within the mobile content rail. Avoid repeating identical baseline errors, retain distinct retry errors, and keep table headings readable.
* Admin UI: Make audit and scheduler tables horizontally scrollable on desktop and mobile, keep audit statuses readable, and preserve manual crawl-mode choices while applying the incremental default after subscription verification.
* Content sync: Include public WordPress pages consistently in the scheduler selector and journal validation, and exclude unsupported Media entries. This also fixes normal publish baseline capture for rules containing pages.
* Content-sync status: Show only the saved active rule scope and deployment target, so superseded baseline warnings do not remain after a successful publish.
* PRO settings: Merge scheduler and deployment-target changes with authoritative remote settings, reject failed reads before saving, and display the saved response after refreshing the local cache.

= 1.0.14 =
* Compatibility: Updated the bundled WP Suite Hub to 2.5.12 so provider abilities expose operation, draft-safety, and human-approval metadata consistently regardless of which active WP Suite plugin owns the shared runtime.

= 1.0.13 =
* Restore safety: Recover the last public slug when a trashed post is restored and republished, even if WordPress retained a `__trashed` desired-slug alias, and repair earlier invalid journal projections before impact planning.
* Content-sync performance: Add Media Library file change tokens and verified release-fingerprint reuse for unchanged WordPress core, plugin, and theme assets so targeted jobs avoid redundant asset downloads and rewrites.
* Baseline safety: Extend release fingerprints to plugin and theme images, fonts, source maps, manifests, and other render dependencies before allowing trusted asset reuse.
* Admin UI: Hide the native WordPress checkbox beneath Mantine switches and add appropriate pointer or disabled cursors.

= 1.0.12 =
* Incremental publishing: Refresh singular listing pages containing Query Loops and complete archive pagination families when published membership, taxonomy assignments, or sticky state changes.
* Targeted content sync: Add scheduler-driven, resumable publish/update/taxonomy/sticky/unpublish/delete processing with manifest-backed tombstones, archive and sitemap reconciliation, completed CloudFront invalidations, verification, and cursor acknowledgement.
* Baseline safety: Require a verified normal publish after release, scope, or deployment-target changes and show actionable stale-baseline status in the admin.
* Trash handling: Preserve the exact last public permalink across repeated trash/restore/trash transitions instead of leaking WordPress `__trashed` aliases into deployment plans.
* Multisite: Add an opt-in full-network content-sync scope for same-origin path-based networks while keeping current-site-only tracking as the default; network tracking requires network activation.
* Premium access: Require an active WP Suite Professional or Agency subscription for incremental publishing and targeted content sync.
* Packaging: Include and verify the content-journal runtime in canonical plugin builds.

= 1.0.11 =
* Compatibility: Declared compatibility with WordPress 7.1.

= 1.0.10 =
* Multisite: Store Hub ownership per site and recognize network-activated owners when selecting the shared Hub runtime.
* Hub admin: Load the WebCrypto vendor before the shared admin bundle.

= 1.0.9 =
* Dependency: Rebuilt the bundled WP Suite Hub and Amplify vendor runtime with exact supported SmartCloud Amplify UI 6.15.5/3.6.5/6.15.5 versions.

= 1.0.8 =
* Compatibility: Restored ownership-safe WP Suite Theme CSS fragment updates on WordPress-managed Custom CSS storage.
* Fixed: Pointed exporter runtime configuration at the root-level virtual WP Suite license and configuration endpoints instead of the retired uploads directory.
* Compatibility: Renamed the exporter runtime field from `uploadUrl` to `virtualAssetBaseUrl`, while retaining legacy input support for queued jobs created before the update.

= 1.0.7 =
* Packaging: Renamed the bundled shared runtime directory to `smartcloud-wpsuite`.
* Migration: Made `smartcloud-wpsuite` the canonical admin, option, and REST namespace while retaining legacy aliases and site-settings fallback for rolling upgrades.
* Cleanup: Added multisite-aware uninstall removal for Static Publisher options and its complete uploads runtime, logs, and export tree without touching shared WP Suite licences.

= 1.0.6 =
* Maintenance: Refreshed the Static Publisher admin and exporter package chain, AWS SDK/browser tooling, and dependency security fixes.
* Compatibility: Updated the bundled shared Hub runtime to 2.5.7.

= 1.0.5 =
* Shared Hub: Added ownership-safe WP Suite Theme CSS fragment updates and hardened the frontend settings bootstrap for CSS-rich configuration values.
* Compatibility: Updated the bundled shared Hub runtime to 2.5.6.

= 1.0.4 =
* Fix: Made the shared WP Suite Abilities foundation safe to load from multiple product plugin paths without redeclaring its base provider class.
* Compatibility: Updated the bundled shared Hub runtime to 2.5.5 so existing sites re-elect a current Hub owner after upgrading.

= 1.0.3 =
* Incremental publishing: Added a safe change-token provider hook for public routes backed by theme or plugin files.
* Admin: Restored ordered and unordered list markers in the documentation sidebar without loading global Mantine CSS.

= 1.0.2 =
* Admin: Removed obsolete server-side Node.js and Playwright diagnostics from the job queue screen.

= 1.0.1 =
* Compatibility: Refined paid-feature handling in preparation for upcoming WP Suite Agency subscriptions.

= 1.0.0 =
* Initial release.
* WordPress admin for static publisher configuration and queue control.
* Runtime file generation under uploads directory.
* Secure REST endpoints with capability and nonce checks.
* Playwright-based static export integration with S3 and CloudFront workflow.

Full operator guidance for older releases is preserved in the public [historical upgrade archive](https://github.com/smartcloudsol/static-publisher/blob/main/CHANGELOG-HISTORY.md).

== Upgrade Notice ==

= 1.2.25 =
No configuration changes are required for standard publishing.

= 1.2.24 =
Update alongside other WP Suite plugins to keep the shared Admin MCP settings consistent.

= 1.2.11 =
Updates the shared WP Suite Hub for more reliable passkey MFA status and preserves existing authenticator preferences. Republish your static site to apply the updated sign-in experience.

= 1.2.10 =
Update the separately installed Exporter to 1.2.19 to use incremental configuration changes. Keep any active publish running; update the coordinator only while all shared publishing runners are idle.

= 1.2.9 =
Update installed WP Suite plugins together to keep their shared Hub compatible.

= 1.2.8 =
Update WP Suite plugins together and reload open administration pages to use the updated shared authentication bundle.

= 1.2.7 =
Use Exporter 1.2.17. Review journal cleanup under Maintenance. Initialized profiles need verified discovery; unused profiles need explicit declarations. Old cursors require a full-publish baseline. If GitHub 1.2.8 is installed, reinstall this package manually.

= 1.2.5 =
When using multiple WP Suite plugins, update them together and reload open administration pages. The standalone exporter runner is updated separately.

= 1.2.4 =
Update your WP Suite plugins together, then reload the administration page. If prompted, reconnect your existing site.

= 1.2.1 =
Update the WP Suite plugins together to use the revised shared admin. Saving a profile preserves the active backend; select Active backend explicitly to switch it.


= 1.2.0 =
Update the exporter to 1.2.0 before enabling backend profiles. Drain legacy jobs, configure separate destinations and run a full first publication. Profile mode requires local rendering and rewriting.

= 1.1.1 =
Updates the bundled shared Hub without changing publishing settings. Shadow-runtime asset discovery requires a separate exporter/workers 1.1.84 update and an affected-page recrawl; this plugin update does not deploy the external runner.

= 1.1.0 =
WP Suite admin navigation now groups everyday tasks by capability and detailed settings under Advanced. Existing settings and bookmarked admin URLs remain available; no configuration migration is required.

= 1.0.27 =
Install @smart-cloud/publisher-exporter 1.1.83 on each queue-runner host and restart the runner after active jobs finish. Additional stylesheet URLs are optional; review their sources before adding them in WP Suite General Settings. Existing exports and queue configuration need no migration.

= 1.0.26 =
Install exporter 1.1.81. Cross-account targets need the updated worker stack, exact S3-only role/external ID and regenerated remote-workers.json. Configure the coordinator's named AWS profile separately. See the linked historical upgrade archive.

= 1.0.25 =
Install exporter 1.1.74 and restart the runner. Keep page-cache purge disabled until the adapter proves safe MISS-to-HIT behavior. The first incremental crawl may render all supported pages. See the linked historical upgrade archive.

= 1.0.24 =
Install exporter 1.1.72 after active jobs finish. Worker 1.1.71 remains valid for the counter fix; older workers need the launch/progress updates and regenerated config. Review batch sizes and republish earlier rewrite targets. See the linked historical upgrade archive.

= 1.0.23 =
Install exporter 1.1.65 and restart the runner. Before Lambda delegation, deploy the updated worker stack and its remote-workers.json with functions.asset. Saved local/remote settings stay unchanged until an explicit save. See the linked historical upgrade archive.

= 1.0.22 =
Install exporter 1.1.63, restart the runner and refresh Composer MCP discovery. Scheduling returns job_id for read-only status. Complete a normal publish before standard content-sync jobs to establish the target/rule baseline. See the linked historical upgrade archive.

= 1.0.21 =
Install exporter 1.1.62 on every host. Lambda delegation requires updated worker CDK and regenerated remote-workers.json. Remove obsolete PUBLISHER_REMOTE_* cron variables; crawl for Consent candidates and publish for targeted sync. See the linked historical upgrade archive.

= 1.0.20 =
AI Kit release gating needs exporter 1.1.54: install it, let the scheduler evaluate saved content-sync rules, then publish successfully before expecting gated Knowledge Sync. This optional gate is not required for normal publishing. See the linked historical upgrade archive.

= 1.0.19 =
Install @smart-cloud/publisher-exporter 1.1.52 on every runner host, then complete one normal full or incremental publish to establish the new release baseline before resuming targeted content sync.

= 1.0.16 =
Theme-specific taxonomy archives need matching theme routing, then a normal full/incremental publish to establish the release baseline. Existing retries keep their impact plans and are safely superseded by that publish. See the linked historical upgrade archive.

= 1.0.15 =
Review content-sync rules and add Page where needed; remove Media if previously selected. Save PRO Scheduler Settings, then run one successful normal full or incremental publish to establish a baseline for the updated release and scope. Previously overwritten rules must be re-entered.

= 1.0.14 =
Recommended for sites running AI Kit or other Composer ability providers alongside Static Publisher. The shared Hub now preserves operation and review-safety metadata independently of runtime ownership order.

= 1.0.13 =
Recommended for sites using targeted content sync. Run one successful normal full or incremental publish after upgrading to establish the new release baseline and populate trusted Media Library asset tokens.

= 1.0.12 =
Recommended for Query Loops/paginated archives and targeted content sync. Complete a normal publish to establish the baseline. Multisite subsite tracking is opt-in and requires network activation. See the linked historical upgrade archive.

= 1.0.11 =
Declares compatibility with WordPress 7.1.

= 1.0.10 =
Recommended for multisite installations using the shared WP Suite Hub.

= 1.0.9 =
Recommended dependency refresh away from deprecated SmartCloud Amplify UI releases.

= 1.0.5 =
Recommended compatibility update for safe shared WP Suite Theme CSS management and reliable frontend bootstrap data when CSS-rich settings are present.

= 1.0.4 =
Recommended compatibility update for sites running multiple WP Suite plugins. It prevents a shared Abilities class redeclaration during plugin loading or updates.

= 1.0.3 =
Adds incremental change-token support for file-backed public routes and improves documentation sidebar readability. No configuration changes are required.

= 1.0.2 =
Small admin cleanup. No configuration changes are required.

= 1.0.1 =
Recommended compatibility update in preparation for upcoming WP Suite Agency subscriptions. No configuration changes are required.

= 1.0.0 =
Initial release.
