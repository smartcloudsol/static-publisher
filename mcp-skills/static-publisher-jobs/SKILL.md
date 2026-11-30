---
name: static-publisher-jobs
description: Inspect and schedule Static Publisher jobs
---
# Inspect and schedule Static Publisher jobs

Inspect the connected site's advertised abilities and schemas. For a missing or uncertain target, explain that `smartcloud-static-publisher/list-targets` can retrieve choices and ask whether to call it. For missing or uncertain content-sync rules, similarly ask before calling `smartcloud-static-publisher/list-content-sync-rules`. Copy the returned target and schedulable rule ID exactly; do not guess them.

With Site Builder access, `smartcloud-static-publisher-get-config` reads the current profile's target address, link format, logging, navigation timeout, exporter and output directories, and S3 bucket, prefix and region. The revision identifies the saved configuration.

Use `smartcloud-static-publisher-update-config` with the latest revision and the requested fields. Supported fields are `urlRewriteMode`, `logLevel`, `verbose`, and `navigationTimeoutMs`. On conflict, reread the configuration before preparing a new patch. Schedule a separate job if the user wants to run the updated configuration.

For an authorized job, call `smartcloud-static-publisher/schedule-job` with job and target. Jobs are crawl, deploy, publish or content-sync. Supply `job_type` of `full` or `incremental` for crawl and publish. Supply `content_sync_rule` for content-sync. When the client negotiates MCP Tasks, follow the returned `taskId` with `tasks/get`. Otherwise retain the returned `job_id` and call `smartcloud-static-publisher/get-job-status`. Report the actual outcome from the final status. Cancelling a task has cooperative semantics and the shared Publisher job may continue.

For wpsuite.io production, update the DEV WordPress export source and use Static Publisher; do not write directly to the production serving bucket.
