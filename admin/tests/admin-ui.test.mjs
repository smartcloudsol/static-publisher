import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { createRequire } from "node:module";
import { fileURLToPath } from "node:url";
import test from "node:test";

// Browser tooling is already part of the exporter workspace. No HTTP server or
// live WordPress connection is needed: all fixture requests stay in Playwright.
const requireExporter = createRequire(
  new URL("../../exporter/package.json", import.meta.url),
);
const { build } = requireExporter("esbuild");
const { chromium } = requireExporter("playwright");
const ts = requireExporter("typescript");
const contractSource = readFileSync(
  new URL("../../exporter/src/content-sync-contract.ts", import.meta.url),
  "utf8",
);
const contractCode = ts.transpileModule(contractSource, {
  compilerOptions: {
    module: ts.ModuleKind.ESNext,
    target: ts.ScriptTarget.ES2022,
  },
}).outputText;
const {
  canonicalizeContentSyncScope,
  contentSyncScopeFingerprint,
  contentSyncTargetFingerprint,
  sha256Fingerprint,
} = await import(
  `data:text/javascript;base64,${Buffer.from(contractCode).toString("base64")}`
);
const adminDir = fileURLToPath(new URL("..", import.meta.url));
const mocks = {
  "@smart-cloud/publisher-core": `
    export const getStore = async () => ({});
    export const reloadConfig = async () => {};
    export const getStoreSelect = () => ({getConfig: () => window.fixtureConfig});
  `,
  "@smart-cloud/wpsuite-core":
    "export const getWpSuite = () => window.WpSuite;",
  "@wordpress/i18n": "export const __ = (value) => value;",
  "./paid-features/config": `
    export async function getProAccessStatus() {
      window.accessRequests = (window.accessRequests || 0) + 1;
      if (window.holdAccess) await new Promise(resolve => window.releaseAccess = resolve);
      return {isLinked: true, hasSubscription: true};
    }
    export const loadRemoteProConfig = async () => window.fixtureConfig;
    export const saveRemoteProConfig = async patch => Object.assign(window.fixtureConfig, patch);
  `,
};
const bundle = await build({
  absWorkingDir: adminDir,
  stdin: {
    contents:
      "import '@mantine/core/styles.css'; import '@mantine/notifications/styles.css'; import './src/index.tsx';",
    resolveDir: adminDir,
    loader: "tsx",
  },
  bundle: true,
  write: false,
  outdir: "/tmp/static-publisher-admin-ui-test",
  jsx: "automatic",
  define: { __WPSUITE_PREMIUM__: "true", "process.env.NODE_ENV": '"test"' },
  plugins: [
    {
      name: "fixture-services",
      setup(plugin) {
        plugin.onResolve({ filter: /./ }, ({ path }) =>
          Object.hasOwn(mocks, path)
            ? { path, namespace: "fixture" }
            : undefined,
        );
        plugin.onLoad({ filter: /./, namespace: "fixture" }, ({ path }) => ({
          contents: mocks[path],
          loader: "js",
        }));
      },
    },
  ],
});
const js = bundle.outputFiles.find((file) => file.path.endsWith(".js")).text;
const css = bundle.outputFiles.find((file) => file.path.endsWith(".css")).text;
// Some headless hosts never deliver animation frames through the GPU path,
// which stalls Playwright's click stability checks despite visible controls.
const browser = await chromium.launch({
  headless: true,
  args: ["--disable-gpu", "--disable-software-rasterizer"],
});

const longBaselineReason =
  "The installed WordPress release changed after the last verified content-sync baseline. Run a successful full or incremental publish to establish a new baseline.";
const longConsumerId =
  "content-sync:64a976a57b30a414fbbd314318b474899adb974efdd5fa3f8af1c58832d67e40";
const distinctRetryError =
  "The content-sync request failed after retrying https://source.example.test/wp-json/smartcloud-static-publisher/v1/content-sync/acknowledgement because the connection timed out.";

function runtimeFixture(config, currentStatus, cardPresentation) {
  const targetFingerprint = contentSyncTargetFingerprint({
    sourceOrigin: config.sourceOrigin,
    targetOrigin: config.targetOrigin,
    deploymentProfile: "",
    s3Bucket: config.s3.bucket,
    s3Prefix: config.s3.prefix,
    cloudFrontDistributionId: config.cloudFront.distributionId,
    urlRewriteMode: config.urlRewriteMode,
    extraReplacements: {},
  });
  const savedRule = config.scheduler.rules[0];
  const rules = {};
  const entries = {};
  // Use the exporter's real contract functions to generate independent fixture
  // keys; a typo in the browser selector must not reproduce itself in tests.
  for (const [rule, status, consumerId] of [
    [
      { ...savedRule, postTypes: ["post"] },
      currentStatus === "ready" ? "required" : "ready",
      "historical-scope",
    ],
    [savedRule, currentStatus, "current-saved-scope"],
  ]) {
    const scopeFingerprint = contentSyncScopeFingerprint(
      config.sourceOrigin,
      rule.id,
      canonicalizeContentSyncScope(rule),
    );
    const coalesceKey = `content-sync:${rule.id}:${sha256Fingerprint({
      scopeFingerprint,
      targetFingerprint,
    }).slice(0, 32)}`;
    rules[coalesceKey] = {
      ruleId: rule.id,
      coalesceKey,
      consumerId,
      committedSequence: 5,
      observedHeadSequence: 5,
      baselineStatus: status,
      baselineReason:
        status === "required" ? `${consumerId} needs a baseline` : null,
    };
    if (status === "ready")
      entries[coalesceKey] = {
        ruleId: rule.id,
        coalesceKey,
        consumerId,
        verifiedAt: "2026-09-06T15:00:00Z",
      };
    if (consumerId === "current-saved-scope" && cardPresentation) {
      Object.assign(rules[coalesceKey], {
        consumerId: longConsumerId,
        baselineReason: longBaselineReason,
        retryAttempt: 12,
        nextRetryAt: "2026-09-06T17:45:12.123Z",
        lastError:
          cardPresentation === "duplicate"
            ? longBaselineReason
            : distinctRetryError,
      });
      // A stale baseline remains in the store and still shows when it was
      // verified; this is the real overflowing card shape from the operator UI.
      entries[coalesceKey] = {
        ruleId: rule.id,
        coalesceKey,
        consumerId: longConsumerId,
        verifiedAt: "2026-09-06T15:00:00.123Z",
      };
    }
  }
  return { state: { rules }, baseline: { entries } };
}

async function openFixture(
  viewport,
  holdAccess = false,
  currentBaselineStatus = null,
  cardPresentation = null,
  currentProgress = null,
  lambdaConfigOverride = null,
  navigation = {},
) {
  const page = await browser.newPage({ viewport });
  let savedConfig = null;
  const queuedJobs = [];
  page.setDefaultTimeout(5000);
  const errors = [];
  page.on("pageerror", (error) => errors.push(error.message));
  await page.addInitScript(
    ({ holdAccess, lambdaConfigOverride }) => {
      window.holdAccess = holdAccess;
      window.fixtureConfig = {
        sourceOrigin: "https://source.example.test",
        targetOrigin: ".",
        ignoreHttpsErrors: false,
        urlRewriteMode: "relative",
        exporterDir: "",
        noJavaScriptRenderPathPrefixes: [],
        seedPaths: ["/"],
        generated404RequestPath: "",
        sitemapPaths: ["/sitemap.xml"],
        allowedAssetHosts: [],
        assetPathPrefixes: [],
        blockedPathPrefixes: [],
        blockedSearchFragments: [],
        changeTokenDependencies: {
          optionNames: ["fixture_global_option"],
          actionHooks: ["fixture/settings_updated"],
        },
        pageCache: { purgeBeforeCrawl: true },
        extraReplacements: {},
        postCrawlCopyMap: {},
        outputDir: "export",
        logDir: "logs",
        concurrency: 1,
        assetDownloadConcurrency: 1,
        rewriteConcurrency: 1,
        remoteWorkers: {
          render: { enabled: false, concurrency: 4, maxAttempts: 2 },
        },
        maxPages: 0,
        verbose: false,
        logLevel: "info",
        s3SyncMode: "sdk-upload-only",
        s3: {
          bucket: "fixture-bucket",
          prefix: "",
          region: "eu-central-1",
          htmlCacheControl: "",
          assetCacheControl: "",
        },
        cloudFront: { distributionId: "", invalidationPaths: ["/*"] },
        defaultDeploymentProfile: "",
        deploymentProfiles: {},
        scheduler: {
          enabled: true,
          timezone: "UTC",
          rules: [
            {
              id: "hourly-content-sync",
              command: "content-sync",
              enabled: true,
              intervalMinutes: 60,
              postTypes: ["page", "post"],
            },
          ],
        },
      };
      if (lambdaConfigOverride) {
        window.fixtureConfig = {
          ...window.fixtureConfig,
          ...lambdaConfigOverride,
          remoteWorkers: {
            ...window.fixtureConfig.remoteWorkers,
            ...(lambdaConfigOverride.remoteWorkers || {}),
          },
        };
      }
      window.WpSuite = {
        siteSettings: {
          accountId: "fixture",
          siteId: "fixture",
          siteKey: "fixture",
        },
        restUrl: "/suite",
        nonce: "fixture",
        plugins: {
          staticPublisher: {
            restUrl: "/publisher",
            nonce: "fixture",
            settings: window.fixtureConfig,
          },
        },
      };
    },
    { holdAccess, lambdaConfigOverride },
  );
  await page.route("**/*", async (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path === "/")
      return route.fulfill({
        contentType: "text/html",
        body: `<!doctype html><html><head><link rel="stylesheet" href="/app.css"></head><body style="margin:0">${navigation.unified ? '<div id="launch"></div><div id="wpsuite-product-details" data-wpsuite-product="static-publishing"><div id="smartcloud-static-publisher-admin"></div></div>' : '<div id="root"></div>'}<script src="/app.js"></script></body></html>`,
      });
    if (path === "/app.js")
      return route.fulfill({ contentType: "text/javascript", body: js });
    if (path === "/app.css")
      return route.fulfill({ contentType: "text/css", body: css });
    const config = await page.evaluate(state => state ? (window.fixtureStateConfig ?? window.fixtureConfig) : window.fixtureConfig, path === "/publisher/state");
    let json;
    if (path === "/publisher/configuration-rebuild") {
      return route.fulfill({ json: navigation.rebuildPreview ?? { required: false, canRestart: false, reason: "", profile: null } });
    } else if (path === "/publisher/jobs" && route.request().method() === "POST") {
      queuedJobs.push(route.request().postDataJSON());
      if (navigation.rejectJobs) return route.fulfill({ status: 409, json: { message: "Runner baseline needs refresh." } });
      json = { message: "queued" };
    } else if (path === "/publisher/config" && route.request().method() === "POST") {
      savedConfig = route.request().postDataJSON();
      json = { config: savedConfig, message: "Configuration saved." };
    } else if (
      path === "/publisher/change-token-revision" &&
      route.request().method() === "POST"
    ) {
      json = {
        success: true,
        revision: 2,
        updatedAt: "2026-09-22T10:00:00Z",
        message: "All page change tokens were invalidated.",
      };
    } else if (path === "/publisher/state")
      json = {
        config,
        hasSavedConfiguration: navigation.hasSavedConfig ?? true,
        availableLogs: [],
        queueItems: [],
        queueLength: 0,
        currentRun: currentProgress
          ? {
              id: "fixture-publish",
              command: "publish",
              crawlMode: "incremental",
              status: "running",
              createdAt: "2026-09-19T13:57:42+00:00",
            }
          : null,
        currentProgress,
        currentCrawlEvent: null,
        lastRun: null,
        schedulerState: {},
        lockActive: false,
        contentSync: currentBaselineStatus
          ? runtimeFixture(config, currentBaselineStatus, cardPresentation)
          : null,
      };
    else if (path.includes("post-types"))
      json = {
        items: [
          {
            slug: "page",
            label: "Page",
            hasArchive: false,
            hierarchical: true,
          },
          {
            slug: "post",
            label: "Post",
            hasArchive: false,
            hierarchical: false,
          },
        ],
      };
    else if (path.includes("audit"))
      json = {
        page: 1,
        total: 3,
        totalPages: 1,
        items: ["idle", "retry-wait", "baseline-required"].map((status, i) => ({
          id: String(i),
          occurredAt: "2026-09-06T07:27:11.807Z",
          eventType: "content-sync-baseline-required",
          status,
          jobId: "fixture-publish-job",
          command: "publish",
          actor: "queue-runner",
          message:
            "No verified normal-release baseline exists for this rule scope.",
          details: { ruleId: "hourly-content-sync", headSequence: 0 },
        })),
      };
    else if (path === "/suite/update-site-settings") json = {};
    else
      return route.fulfill({
        status: 404,
        json: { message: `Unexpected fixture request: ${path}` },
      });
    return route.fulfill({ json });
  });
  await page.goto(`https://publisher.example.test/${navigation.search || ""}`);
  try {
    if (navigation.expectedSection) {
      await page.locator(".mantine-NavLink-root[data-active]").filter({ hasText: navigation.expectedSection }).waitFor();
    } else {
      await page.getByRole("textbox", { name: /^Crawl mode/ }).waitFor();
    }
  } catch (error) {
    throw new Error(
      `${error.message}\nBrowser errors: ${errors.join("; ")}\n${await page
        .locator("body")
        .innerText()}`,
    );
  }
  return { page, errors, getSavedConfig: () => savedConfig, queuedJobs };
}

// Finish intercepted callbacks before disposing their page; otherwise a polling
// request can evaluate fixture state after page.close() and reject after the test.
async function closeFixture(page) {
  await page.unrouteAll({ behavior: "wait" });
  await page.close();
}

async function choose(page, label, value) {
  await page.getByRole("textbox", { name: new RegExp(`^${label}`) }).click();
  await page.getByRole("option", { name: value, exact: true }).click();
}

try {
  await test("rebuild safeguard blocks ordinary jobs in both views", async () => {
    const { page, queuedJobs } = await openFixture({ width: 1280, height: 1000 }, false, null, null, null, null, { rebuildPreview: { required: true, canRestart: true, reason: "Interrupted", profile: { id: "dev", bindingRevision: 3 }, confirmationToken: "token" } });
    try {
      await page.getByText("Interrupted").first().waitFor();
      assert.equal(await page.getByRole("button", { name: "Queue Job", exact: true }).isDisabled(), true);
      await page.evaluate(() => window.dispatchEvent(new Event("wpsuite-publisher-launch")));
      const dialog = page.getByRole("dialog", { name: "Publish site" });
      await dialog.getByText("Interrupted").waitFor();
      assert.equal(await dialog.getByRole("button", { name: "Queue publishing job" }).isDisabled(), true);
      assert.equal(await dialog.getByRole("button", { name: "Restart full publish" }).isEnabled(), true);
      assert.deepEqual(queuedJobs, []);
    } finally { await closeFixture(page); }
  });
  for (const width of [1280, 390]) {
    await test(`targeted asset refresh controls in dialog and job queue (${width}px)`, async () => {
      const { page, errors, queuedJobs } = await openFixture({ width, height: 1000 });
      const urls = Array.from({ length: 6 }, (_, i) => `/page-${i + 1}/`);
      const multiline = `${urls.join("\r\n")}\r\n\r\n ${urls[0]} `;
      const checkbox = () => page.getByRole("checkbox", { name: "Download assets again for this job" });
      const chooseTask = async (container, label, value) => {
        await container.getByRole("textbox", { name: new RegExp(`^${label}`) }).click();
        await page.getByRole("option", { name: value, exact: true }).click();
      };
      try {
        await page.evaluate(() => window.dispatchEvent(new Event("wpsuite-publisher-launch")));
        const dialog = page.getByRole("dialog", { name: "Publish site", exact: true });
        await dialog.waitFor();
        assert.equal(await checkbox().count(), 0);
        await chooseTask(dialog, "Task", "Export selected URLs");
        assert.equal(await checkbox().isChecked(), false);
        await dialog.getByRole("textbox", { name: "URLs (one per line)" }).fill(multiline);
        if (process.env.PUBLISHER_UI_SCREENSHOTS) await page.screenshot({ path: `/tmp/publisher-refresh-modal-v2-${width}.png` });
        await dialog.getByRole("button", { name: "Open URL list help" }).click();
        await page.locator("#job-url-path").waitFor({ state: "visible" });
        await page.locator(".wpsuite-doc-sidebar .mantine-Drawer-close").click();
        await page.locator("#job-url-path").waitFor({ state: "hidden" });
        await dialog.getByRole("button", { name: "Open asset refresh help" }).click();
        await page.locator("#job-refresh-assets").waitFor({ state: "visible" });
        await page.locator(".wpsuite-doc-sidebar .mantine-Drawer-close").click();
        await page.locator("#job-refresh-assets").waitFor({ state: "hidden" });
        assert.equal(await checkbox().isChecked(), false);
        await checkbox().check();
        await dialog.getByRole("button", { name: "Open asset refresh help" }).click();
        await page.locator("#job-refresh-assets").waitFor({ state: "visible" });
        await page.locator(".wpsuite-doc-sidebar .mantine-Drawer-close").click();
        await page.locator("#job-refresh-assets").waitFor({ state: "hidden" });
        assert.equal(await checkbox().isChecked(), true);
        await dialog.getByRole("button", { name: "Queue publishing job" }).click();
        await dialog.waitFor({ state: "hidden" });
        assert.deepEqual(queuedJobs.at(-1), { command: "url", urls, refreshAssets: true });
        await page.evaluate(() => window.dispatchEvent(new Event("wpsuite-publisher-launch")));
        await dialog.waitFor();
        await chooseTask(dialog, "Task", "Export selected URLs");
        await checkbox().check();
        await chooseTask(dialog, "Task", "Export and publish");
        assert.equal(await checkbox().count(), 0);
        await chooseTask(dialog, "Task", "Retry timed-out pages");
        assert.equal(await checkbox().isChecked(), false);
        await checkbox().check();
        await dialog.getByRole("button", { name: "Queue publishing job" }).click();
        await dialog.waitFor({ state: "hidden" });
        assert.deepEqual(queuedJobs.at(-1), { command: "retry-timeouts", refreshAssets: true });

        const command = page.getByRole("textbox", { name: /^Command/ });
        const commandBox = await command.boundingBox();
        await chooseTask(page, "Command", "url (selected URLs)");
        const afterBox = await command.boundingBox();
        assert.ok(Math.abs(commandBox.x - afterBox.x) < 1 && Math.abs(commandBox.width - afterBox.width) < 1);
        assert.equal(await checkbox().isChecked(), false);
        const input = page.getByRole("textbox", { name: "URLs (one per line)", exact: true });
        await input.fill(multiline);
        const inputBox = await input.boundingBox();
        for (const label of ["Command", "Crawl mode", "Deployment profile", "Content-sync rule"]) {
          const box = await page.getByRole("textbox", { name: new RegExp(`^${label}`) }).boundingBox();
          assert.ok(inputBox.y >= box.y + box.height, `${label} must be above URL list`);
        }
        await page.getByRole("button", { name: "Open URL list help" }).click();
        await page.locator("#job-url-path").waitFor({ state: "visible" });
        await page.locator(".wpsuite-doc-sidebar .mantine-Drawer-close").click();
        await page.locator("#job-url-path").waitFor({ state: "hidden" });
        await checkbox().scrollIntoViewIfNeeded();
        if (process.env.PUBLISHER_UI_SCREENSHOTS) await page.screenshot({ path: `/tmp/publisher-refresh-details-v2-${width}.png` });
        await checkbox().check();
        const queued = page.waitForResponse(response => response.url().endsWith("/publisher/jobs") && response.request().method() === "POST");
        await page.getByRole("button", { name: "Queue Job", exact: true }).click();
        await queued;
        assert.deepEqual(queuedJobs.at(-1), { command: "url", urls, refreshAssets: true });
        await chooseTask(page, "Command", "publish");
        assert.equal(await checkbox().count(), 0);
        await chooseTask(page, "Command", "retry-timeouts");
        assert.equal(await checkbox().isChecked(), false);
        await page.getByRole("button", { name: "Open asset refresh help" }).click();
        await page.locator("#job-refresh-assets").waitFor({ state: "visible" });
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth + 1));
        assert.deepEqual(errors, []);
      } finally { await closeFixture(page); }
    });
  }
  for (const width of [1280, 390]) {
    await test(`Compact publishing dialog queues saved target settings from collapsed details (${width}px)`, async () => {
      const { page, errors, queuedJobs, getSavedConfig } = await openFixture({ width, height: 1000 }, false, null, null, null,
        { awsProfile: "base-runner", defaultDeploymentProfile: "production", deploymentProfiles: { production: { awsProfile: "prod-runner", targetOrigin: "https://published.example.test", s3: { bucket: "prod-bucket", prefix: "www/" } } } },
        { unified: true });
      try {
        assert.equal(await page.getByText("Sitemap-based export control panel for static publishing workflows.").count(), 0);
        await page.evaluate(() => {
          document.getElementById("wpsuite-product-details").hidden = true;
          window.smartcloudWpSuiteSurfaces["static-publishing"](document.getElementById("launch"));
        });
        await page.getByRole("button", { name: "Publish…", exact: true }).click();
        const dialog = page.getByRole("dialog", { name: "Publish site", exact: true });
        await dialog.waitFor();
        await page.waitForFunction(() => document.querySelector('input[value="prod-runner"]'));
        assert.equal(await dialog.getByRole("textbox", { name: "AWS profile", exact: true }).getAttribute("readonly"), "");
        assert.equal(await dialog.getByRole("textbox", { name: "Target", exact: true }).inputValue(), "Configured default: production");
        assert.match(await dialog.innerText(), /prod-bucket\/www\//);
        await dialog.getByRole("button", { name: "Queue publishing job", exact: true }).click();
        await dialog.waitFor({ state: "hidden" });
        assert.deepEqual(queuedJobs, [{ command: "publish", crawlMode: "full" }]);
        assert.equal(getSavedConfig(), null, "Launching does not write saved configuration");
        assert.deepEqual(errors, []);
      } finally { await closeFixture(page); }
    });
  }
  await test("Compact publishing dialog disables unpaid tasks and cancellation never queues", async () => {
    const { page, errors, queuedJobs } = await openFixture({ width: 1280, height: 1000 }, true);
    try {
      await page.evaluate(() => window.dispatchEvent(new Event("wpsuite-publisher-launch")));
      const dialog = page.getByRole("dialog", { name: "Publish site", exact: true });
      await dialog.getByRole("textbox", { name: "Export mode", exact: true }).click();
      assert.equal(await page.getByRole("option", { name: "Incremental export (Pro)", exact: true }).getAttribute("data-combobox-disabled"), "true");
      await page.keyboard.press("Escape");
      await dialog.getByRole("textbox", { name: "Task", exact: true }).click();
      assert.equal(await page.getByRole("option", { name: "Synchronize content (Pro)", exact: true }).getAttribute("data-combobox-disabled"), "true");
      await page.keyboard.press("Escape");
      await dialog.getByRole("button", { name: "Cancel", exact: true }).click();
      assert.deepEqual(queuedJobs, []);
      assert.deepEqual(errors, []);
    } finally { await closeFixture(page); }
  });
  await test("Compact publishing dialog preserves task and displays canonical queue errors", async () => {
    const { page, queuedJobs } = await openFixture({ width: 1280, height: 1000 }, false, null, null, null, null, { rejectJobs: true });
    try {
      await page.evaluate(() => window.dispatchEvent(new Event("wpsuite-publisher-launch")));
      const dialog = page.getByRole("dialog", { name: "Publish site", exact: true });
      await dialog.getByRole("textbox", { name: "Task", exact: true }).click();
      await page.getByRole("option", { name: "Export selected URLs", exact: true }).click();
      assert.equal(await dialog.getByRole("button", { name: "Queue publishing job", exact: true }).isDisabled(), true);
      await dialog.getByRole("textbox", { name: "URLs (one per line)", exact: true }).fill("/selected-page/");
      await dialog.getByRole("button", { name: "Queue publishing job", exact: true }).click();
      await dialog.getByRole("alert").filter({ hasText: "Runner baseline needs refresh." }).waitFor();
      assert.deepEqual(queuedJobs, [{ command: "url", urls: ["/selected-page/"] }]);
      assert.equal(await dialog.getByRole("textbox", { name: "URLs (one per line)", exact: true }).inputValue(), "/selected-page/");
    } finally { await closeFixture(page); }
  });

  await test("Compact content sync uses the selected saved target and exact enabled rule", async () => {
    const { page, queuedJobs } = await openFixture({ width: 1280, height: 1000 }, false, null, null, null,
      { deploymentProfiles: { staging: { awsProfile: "staging-profile" } },
        scheduler: { enabled: true, rules: [{ id: "staging-sync", command: "content-sync", enabled: true, deploymentProfile: "staging", intervalMinutes: 60, postTypes: ["post"] },
          { id: "disabled-sync", command: "content-sync", enabled: false, deploymentProfile: "staging", intervalMinutes: 60, postTypes: ["post"] }] } });
    try {
      await page.waitForFunction(() => document.querySelector('input[value="incremental"]'));
      await page.evaluate(() => window.dispatchEvent(new Event("wpsuite-publisher-launch")));
      const dialog = page.getByRole("dialog", { name: "Publish site", exact: true });
      await dialog.getByRole("textbox", { name: "Task", exact: true }).click();
      await page.getByRole("option", { name: "Synchronize content (Pro)", exact: true }).click();
      await dialog.getByRole("textbox", { name: "Target", exact: true }).click();
      await page.getByRole("option", { name: "staging", exact: true }).click();
      assert.equal(await dialog.getByRole("textbox", { name: "AWS profile", exact: true }).inputValue(), "staging-profile");
      assert.equal(await dialog.getByRole("button", { name: "Queue publishing job", exact: true }).isDisabled(), true);
      await dialog.getByRole("textbox", { name: "Content-sync rule", exact: true }).click();
      assert.equal(await page.getByRole("option", { name: "disabled-sync", exact: true }).count(), 0);
      await page.getByRole("option", { name: "staging-sync", exact: true }).click();
      await dialog.getByRole("button", { name: "Queue publishing job", exact: true }).click();
      await dialog.waitFor({ state: "hidden" });
      assert.deepEqual(queuedJobs, [{ command: "content-sync", deploymentProfile: "staging", contentSyncRuleId: "staging-sync" }]);
    } finally { await closeFixture(page); }
  });

  await test("Launch refreshes canonical setup after onboarding without overwriting a detailed draft", async () => {
    const { page, queuedJobs, getSavedConfig } = await openFixture({ width: 1280, height: 1000 }, false);
    let release;
    try {
      await page.getByText("Configuration", { exact: true }).click();
      const draft = page.getByRole("textbox", { name: /^Target origin/ });
      await draft.fill("https://unsaved.example.test");
      await page.evaluate(() => {
        window.fixtureStateConfig = { ...window.fixtureConfig, targetOrigin: "https://newly-saved.example.test", awsProfile: "newly-saved-profile",
          s3: { ...window.fixtureConfig.s3, bucket: "newly-saved-bucket" } };
        window.dispatchEvent(new CustomEvent("wpsuite-product-saved", { detail: { id: "static-publishing" } }));
      });
      const held = new Promise(resolve => { release = resolve; });
      await page.route("**/publisher/state", async route => { await held; await route.fallback(); });
      await page.evaluate(() => window.dispatchEvent(new Event("wpsuite-publisher-launch")));
      const dialog = page.getByRole("dialog", { name: "Publish site", exact: true });
      await dialog.getByRole("status").filter({ hasText: "Loading current publishing settings" }).waitFor();
      assert.equal(await dialog.getByRole("button", { name: "Queue publishing job", exact: true }).isDisabled(), true);
      release();
      await dialog.getByText(/newly-saved-bucket/).waitFor();
      assert.match(await dialog.innerText(), /https:\/\/newly-saved.example.test/);
      assert.equal(await dialog.getByRole("textbox", { name: "AWS profile", exact: true }).inputValue(), "newly-saved-profile");
      assert.equal(await draft.inputValue(), "https://unsaved.example.test");
      await dialog.getByRole("button", { name: "Cancel", exact: true }).click();
      assert.equal(getSavedConfig(), null);
      assert.deepEqual(queuedJobs, []);
    } finally { release?.(); await closeFixture(page); }
  });
  await test("Failed launch refresh cannot queue from a stale saved snapshot", async () => {
    const { page, queuedJobs } = await openFixture({ width: 1280, height: 1000 }, false);
    try {
      await page.route("**/publisher/state", route => route.fulfill({ status: 503, json: { message: "Current publishing settings are unavailable." } }));
      await page.evaluate(() => window.dispatchEvent(new Event("wpsuite-publisher-launch")));
      const dialog = page.getByRole("dialog", { name: "Publish site", exact: true });
      await dialog.getByRole("alert").filter({ hasText: "Current publishing settings are unavailable." }).waitFor();
      assert.equal(await dialog.getByRole("button", { name: "Queue publishing job", exact: true }).isDisabled(), true);
      assert.deepEqual(queuedJobs, []);
    } finally { await closeFixture(page); }
  });

  await test("Publisher menu navigation updates section, preserves query/hash and supports Back/Forward", async () => {
    const { page, errors } = await openFixture({ width: 1440, height: 1000 }, false, null, null, null, null,
      { search: "?page=smartcloud-static-publisher&keep=1#rail", expectedSection: "Jobs" });
    try {
      await page.getByText("Configuration", { exact: true }).click();
      await page.waitForFunction(() => new URL(location.href).searchParams.get("section") === "configuration");
      assert.equal(new URL(page.url()).searchParams.get("keep"), "1");
      assert.equal(new URL(page.url()).hash, "#rail");
      await page.getByText("Audit Logs", { exact: true }).click();
      await page.waitForFunction(() => new URL(location.href).searchParams.get("section") === "audit");
      await page.evaluate(() => history.back());
      await page.locator(".mantine-NavLink-root[data-active]").filter({ hasText: "Configuration" }).waitFor();
      assert.equal(new URL(page.url()).searchParams.get("section"), "configuration");
      await page.evaluate(() => history.back());
      await page.locator(".mantine-NavLink-root[data-active]").filter({ hasText: "Jobs" }).waitFor();
      assert.equal(new URL(page.url()).searchParams.get("section"), "jobs");
      await page.evaluate(() => history.forward());
      await page.locator(".mantine-NavLink-root[data-active]").filter({ hasText: "Configuration" }).waitFor();
      await page.reload();
      await page.locator(".mantine-NavLink-root[data-active]").filter({ hasText: "Configuration" }).waitFor();
      assert.deepEqual(errors, []);
    } finally { await closeFixture(page); }
  });
  for (const [section, expectedSection] of [
    ["jobs", "Jobs"], ["configuration", "Configuration"],
    ["audit", "Audit Logs"], ["scheduler", "Scheduler Settings"],
    ["extraTargets", "Extra Deployment Targets"],
  ]) {
    await test(`deep link ${section} survives loaded Publisher configuration`, async () => {
      const { page, errors } = await openFixture({ width: 1440, height: 1000 }, false, null, null, null, null, { search: `?section=${section}`, expectedSection });
      try {
        assert.equal(await page.locator(".mantine-NavLink-root[data-active]").innerText(), expectedSection);
        assert.deepEqual(errors, []);
      } finally { await closeFixture(page); }
    });
  }
  for (const [search, hasSavedConfig, expectedSection] of [
    ["", false, "Configuration"], ["?section=unknown", false, "Configuration"],
    ["", true, "Jobs"], ["?section=unknown", true, "Jobs"],
  ]) {
    await test(`Publisher default search=${search} saved=${hasSavedConfig}`, async () => {
      const { page, errors } = await openFixture({ width: 1440, height: 1000 }, false, null, null, null, null, { search, hasSavedConfig, expectedSection });
      try {
        assert.equal(await page.locator(".mantine-NavLink-root[data-active]").innerText(), expectedSection);
        assert.deepEqual(errors, []);
      } finally { await closeFixture(page); }
    });
  }
  for (const [name, viewport] of [
    ["desktop", { width: 1440, height: 1000 }],
    ["mobile", { width: 390, height: 844 }],
  ]) {
    await test(`${name}: audit scrolls with complete statuses; scheduler actions stay reachable`, async () => {
      const { page, errors } = await openFixture(viewport);
      try {
        await page.getByText("Audit Logs", { exact: true }).click();
        const audit = page.getByRole("region", {
          name: "Audit Log",
          exact: true,
        });
        await audit.locator("tbody tr").first().waitFor();
        const geometry = await audit.evaluate((element) => ({
          width: element.clientWidth,
          scrollWidth: element.scrollWidth,
          overflow: getComputedStyle(element).overflowX,
        }));
        assert.ok(
          geometry.scrollWidth > geometry.width,
          JSON.stringify(geometry),
        );
        assert.equal(geometry.overflow, "auto");
        for (const status of ["idle", "retry-wait", "baseline-required"]) {
          const badge = audit.locator(".mantine-Badge-label", {
            hasText: status,
          });
          assert.equal(await badge.textContent(), status);
          assert.equal(
            await badge.evaluate(
              (element) => getComputedStyle(element).textOverflow,
            ),
            "clip",
          );
          assert.ok(
            await badge.evaluate(
              (element) => element.scrollWidth <= element.clientWidth + 1,
            ),
            `${status} must fit its badge`,
          );
        }
        await audit.evaluate((element) => {
          element.scrollLeft = element.scrollWidth;
        });
        assert.ok(await audit.evaluate((element) => element.scrollLeft > 0));
        await page.getByText("Scheduler Settings", { exact: true }).click();
        const scheduler = page.getByRole("region", {
          name: "Scheduler rules",
          exact: true,
        });
        await scheduler.waitFor();
        assert.ok(
          await scheduler.evaluate(
            (element) => element.scrollWidth > element.clientWidth,
          ),
        );
        await scheduler.evaluate((element) => {
          element.scrollLeft = element.scrollWidth;
        });
        const edit = scheduler.locator("tbody tr td:last-child button").first();
        await edit.click();
        await page
          .getByRole("dialog", { name: "Edit scheduler rule" })
          .waitFor();
        assert.equal(
          await page.getByLabel("Rule ID", { exact: true }).inputValue(),
          "hourly-content-sync",
        );
        assert.deepEqual(errors, []);
      } finally {
        await closeFixture(page);
      }
    });
  }

  await test("site-wide dependencies and page-cache controls remain generic", async () => {
    const { page, errors, getSavedConfig } = await openFixture({
      width: 1440,
      height: 1000,
    });
    try {
      await page.getByText("Configuration", { exact: true }).click();
      const optionNames = page.getByRole("textbox", {
        name: /^Watched WordPress options/,
      });
      const actionHooks = page.getByRole("textbox", {
        name: /^Watched WordPress action hooks/,
      });
      assert.equal(await optionNames.inputValue(), "fixture_global_option");
      assert.equal(await actionHooks.inputValue(), "fixture/settings_updated");
      const purgeLabel = page.getByText("Purge page cache before crawl", {
        exact: true,
      });
      const purgeToggle = purgeLabel
        .locator('xpath=ancestor::*[contains(@class,"mantine-Switch-root")]')
        .locator('input[type="checkbox"]');
      assert.equal(await purgeToggle.isChecked(), true);

      await optionNames.fill("custom_theme_css\nfixture_global_option");
      const saved = page.waitForResponse((response) =>
        new URL(response.url()).pathname === "/publisher/config" &&
        response.request().method() === "POST",
      );
      await page
        .getByRole("button", { name: "Save WordPress Configuration" })
        .click();
      await saved;
      assert.deepEqual(getSavedConfig().changeTokenDependencies, {
        optionNames: ["custom_theme_css", "fixture_global_option"],
        actionHooks: ["fixture/settings_updated"],
      });
      assert.deepEqual(getSavedConfig().pageCache, {
        purgeBeforeCrawl: true,
      });

      await page
        .getByRole("button", { name: "Invalidate all page tokens" })
        .click();
      const invalidation = page.waitForResponse((response) =>
        new URL(response.url()).pathname ===
          "/publisher/change-token-revision" &&
        response.request().method() === "POST",
      );
      await page.getByRole("button", { name: "Invalidate tokens" }).click();
      await invalidation;
      assert.deepEqual(errors, []);
    } finally {
      await closeFixture(page);
    }
  });

  await test("common Lambda controls preserve mixed legacy settings until touched", async () => {
    const { page, errors, getSavedConfig } = await openFixture(
      { width: 1440, height: 1000 },
      false,
      null,
      null,
      null,
      {
        concurrency: 1,
        assetDownloadConcurrency: 2,
        rewriteConcurrency: 3,
        remoteWorkers: {
          render: {
            enabled: true,
            concurrency: 4,
            batchSize: 7,
            maxAttempts: 4,
          },
          rewrite: {
            enabled: false,
            concurrency: 5,
            batchSize: 37,
            maxAttempts: 3,
          },
          deploy: {
            enabled: true,
            concurrency: 6,
            batchSize: 73,
            maxAttempts: 5,
          },
        },
      },
    );
    try {
      await page.getByText("Configuration", { exact: true }).click();
      const delegationLabel = page.getByText("Delegate processing to Lambda", {
        exact: true,
      });
      await delegationLabel.waitFor();
      const toggle = delegationLabel
        .locator('xpath=ancestor::*[contains(@class,"mantine-Switch-root")]')
        .locator('input[type="checkbox"]');
      const processingConcurrency = page.getByRole("spinbutton", {
        name: /^Processing concurrency/,
      });
      const renderBatchSize = page.getByRole("spinbutton", {
        name: /^Render batch size/,
      });
      const rewriteBatchSize = page.getByRole("spinbutton", {
        name: /^Rewrite batch size/,
      });
      const deployBatchSize = page.getByRole("spinbutton", {
        name: /^Deploy batch size/,
      });
      const legacyWarning = page.getByText("Legacy Lambda settings differ", {
        exact: true,
      });
      const saveButton = page.getByRole("button", {
        name: "Save WordPress Configuration",
      });
      const waitForConfigSave = () =>
        page.waitForResponse((response) => {
          const request = response.request();
          return (
            new URL(response.url()).pathname === "/publisher/config" &&
            request.method() === "POST"
          );
        });
      await legacyWarning.waitFor();
      assert.equal(await toggle.isChecked(), true);
      assert.equal(await processingConcurrency.inputValue(), "1");
      assert.equal(await renderBatchSize.inputValue(), "7");
      assert.equal(await rewriteBatchSize.inputValue(), "37");
      assert.equal(await deployBatchSize.inputValue(), "73");
      const processingBox = await processingConcurrency.boundingBox();
      const toggleBox = await toggle.boundingBox();
      const renderBox = await renderBatchSize.boundingBox();
      const maxPagesBox = await page
        .getByRole("spinbutton", { name: /^Max pages/ })
        .boundingBox();
      const rewriteBox = await rewriteBatchSize.boundingBox();
      const deployBox = await deployBatchSize.boundingBox();
      assert.ok(processingBox && toggleBox && processingBox.y < toggleBox.y);
      assert.ok(
        renderBox && maxPagesBox && Math.abs(renderBox.y - maxPagesBox.y) <= 1,
      );
      assert.ok(
        rewriteBox && deployBox && Math.abs(rewriteBox.y - deployBox.y) <= 1,
      );
      assert.equal(
        await page.getByText("Delegate page rendering to Lambda").count(),
        0,
      );
      assert.equal(
        await page
          .getByRole("spinbutton", {
            name: /^Lambda rewrite batch size/,
          })
          .count(),
        0,
      );

      await Promise.all([waitForConfigSave(), saveButton.click()]);
      const untouchedSaved = getSavedConfig();
      assert.equal(
        Object.hasOwn(untouchedSaved, "lambdaDelegationEnabled"),
        false,
      );
      assert.equal(
        Object.hasOwn(untouchedSaved, "processingConcurrency"),
        false,
      );
      assert.equal(untouchedSaved.remoteWorkers.render.batchSize, 7);
      assert.deepEqual(
        [
          untouchedSaved.concurrency,
          untouchedSaved.assetDownloadConcurrency,
          untouchedSaved.rewriteConcurrency,
        ],
        [1, 2, 3],
      );
      assert.deepEqual(
        ["render", "rewrite", "deploy"].map((phase) => [
          untouchedSaved.remoteWorkers[phase].enabled,
          untouchedSaved.remoteWorkers[phase].concurrency,
        ]),
        [
          [true, 4],
          [false, 5],
          [true, 6],
        ],
      );
      await legacyWarning.waitFor();

      await renderBatchSize.fill("");
      assert.equal(await renderBatchSize.inputValue(), "");
      await renderBatchSize.fill("10");
      assert.equal(await renderBatchSize.inputValue(), "10");
      await rewriteBatchSize.fill("");
      assert.equal(await rewriteBatchSize.inputValue(), "");
      await rewriteBatchSize.fill("75");
      assert.equal(await rewriteBatchSize.inputValue(), "75");
      await deployBatchSize.fill("");
      assert.equal(await deployBatchSize.inputValue(), "");
      await deployBatchSize.fill("125");
      assert.equal(await deployBatchSize.inputValue(), "125");
      await toggle.uncheck();
      await legacyWarning.waitFor();
      assert.equal(await renderBatchSize.count(), 0);
      assert.equal(await rewriteBatchSize.count(), 0);
      assert.equal(await deployBatchSize.count(), 0);
      assert.equal(await processingConcurrency.count(), 1);
      await processingConcurrency.fill("");
      assert.equal(await processingConcurrency.inputValue(), "");
      await processingConcurrency.fill("8");
      assert.equal(await processingConcurrency.inputValue(), "8");
      await legacyWarning.waitFor({ state: "detached" });
      await toggle.check();
      await Promise.all([waitForConfigSave(), saveButton.click()]);

      const saved = getSavedConfig();
      assert.equal(saved.lambdaDelegationEnabled, true);
      assert.equal(saved.processingConcurrency, 8);
      assert.equal(saved.concurrency, 8);
      assert.equal(saved.assetDownloadConcurrency, 8);
      assert.equal(saved.rewriteConcurrency, 8);
      for (const phase of ["render", "rewrite", "deploy"]) {
        assert.equal(saved.remoteWorkers[phase].enabled, true);
        assert.equal(saved.remoteWorkers[phase].concurrency, 8);
      }
      assert.equal(saved.remoteWorkers.render.maxAttempts, 4);
      assert.equal(saved.remoteWorkers.render.batchSize, 10);
      assert.equal(saved.remoteWorkers.rewrite.batchSize, 75);
      assert.equal(saved.remoteWorkers.rewrite.maxAttempts, 3);
      assert.equal(saved.remoteWorkers.deploy.batchSize, 125);
      assert.equal(saved.remoteWorkers.deploy.maxAttempts, 5);
      assert.deepEqual(errors, []);
    } finally {
      await closeFixture(page);
    }
  });

  await test("Lambda deploy progress counts completed results instead of staged files", async () => {
    const { page, errors } = await openFixture(
      { width: 1440, height: 1000 },
      false,
      null,
      null,
      {
        currentStep: "deploy",
        stepElapsedSec: 23,
        totalElapsedSec: 472,
        details: {
          phase: "deploy-copy",
          index: 700,
          totalFiles: 1038,
          uploaded: 0,
          skipped: 700,
          failed: 0,
          completedBatches: 14,
          totalBatches: 21,
          mode: "lambda-s3-copy",
        },
      },
    );
    try {
      const bodyText = await page.locator("body").innerText();
      assert.match(
        bodyText,
        /Target deployment: 700\/1038 \(67\.4%\)/u,
        bodyText,
      );
      assert.match(bodyText, /Remote batches completed: 14\/21/u, bodyText);
      assert.match(
        bodyText,
        /Received 700\/1038 Lambda result\(s\): copied 0, skipped 700, failed 0\./u,
        bodyText,
      );
      assert.deepEqual(errors, []);
    } finally {
      await closeFixture(page);
    }
  });

  await test("delayed paid access updates an untouched crawl default to incremental", async () => {
    const { page, errors } = await openFixture(
      { width: 1440, height: 1000 },
      true,
    );
    try {
      assert.equal(
        await page.getByRole("textbox", { name: /^Crawl mode/ }).inputValue(),
        "full",
      );
      await page.waitForFunction(
        () => typeof window.releaseAccess === "function",
      );
      await page.evaluate(() => {
        window.holdAccess = false;
        window.releaseAccess();
      });
      await page.waitForFunction(() =>
        document.querySelector('input[value="incremental"]'),
      );
      assert.equal(
        await page.getByRole("textbox", { name: /^Crawl mode/ }).inputValue(),
        "incremental",
      );
      assert.deepEqual(errors, []);
    } finally {
      await closeFixture(page);
    }
  });

  await test("explicit full survives delayed access, PRO save refresh, and command changes", async () => {
    const { page, errors } = await openFixture(
      { width: 1440, height: 1000 },
      true,
    );
    try {
      await choose(page, "Crawl mode", "incremental");
      await choose(page, "Crawl mode", "full");
      await page.waitForFunction(
        () => typeof window.releaseAccess === "function",
      );
      await page.evaluate(() => {
        window.holdAccess = false;
        window.releaseAccess();
      });
      await page.getByText("Scheduler Settings", { exact: true }).click();
      await page
        .getByRole("button", {
          name: "Save PRO Scheduler Settings",
          exact: true,
        })
        .click();
      await page.waitForFunction(() => window.accessRequests >= 2);
      await page.getByText("Jobs", { exact: true }).click();
      assert.equal(
        await page.getByRole("textbox", { name: /^Crawl mode/ }).inputValue(),
        "full",
      );
      await choose(page, "Command", "deploy");
      await choose(page, "Command", "publish");
      assert.equal(
        await page.getByRole("textbox", { name: /^Crawl mode/ }).inputValue(),
        "full",
      );
      assert.deepEqual(errors, []);
    } finally {
      await closeFixture(page);
    }
  });

  for (const status of ["ready", "required"]) {
    await test(`baseline status uses saved scope (${status}), ignoring historical and unsaved scopes`, async () => {
      const { page, errors } = await openFixture(
        { width: 1440, height: 1000 },
        false,
        status,
      );
      try {
        await page.getByText("Scheduler Settings", { exact: true }).click();
        await page.getByText("current-saved-scope", { exact: true }).waitFor();
        assert.equal(
          await page.getByText("historical-scope", { exact: true }).count(),
          0,
        );
        assert.equal(
          await page
            .getByText(
              status === "ready" ? "baseline ready" : "baseline stale",
              { exact: true },
            )
            .count(),
          1,
        );
        await page.getByText("Jobs", { exact: true }).click();
        assert.equal(
          await page
            .getByText("New baseline required", { exact: true })
            .count(),
          status === "required" ? 1 : 0,
        );
        await page.getByText("Scheduler Settings", { exact: true }).click();
        const scheduler = page.getByRole("region", {
          name: "Scheduler rules",
          exact: true,
        });
        await scheduler
          .locator("tbody tr td:last-child button")
          .first()
          .click();
        const modal = page.getByRole("dialog", { name: "Edit scheduler rule" });
        await modal.getByRole("textbox", { name: "Public post types" }).click();
        await page
          .getByRole("option", { name: "Page (page)", exact: true })
          .click();
        await modal
          .getByRole("textbox", { name: "Public post types" })
          .press("Escape");
        await modal
          .getByRole("button", { name: "Save rule", exact: true })
          .click();
        await modal.waitFor({ state: "hidden" });
        assert.match(
          await scheduler.locator("tbody tr td").nth(5).innerText(),
          /^post;/,
        );
        // Save rule updates only the editor draft; until the PRO save succeeds,
        // operational state must continue to describe the persisted page+post scope.
        await page.getByText("current-saved-scope", { exact: true }).waitFor();
        assert.equal(
          await page.getByText("historical-scope", { exact: true }).count(),
          0,
        );
        assert.equal(
          await page
            .getByText(
              status === "ready" ? "baseline ready" : "baseline stale",
              { exact: true },
            )
            .count(),
          1,
        );
        await page.getByText("Jobs", { exact: true }).click();
        assert.equal(
          await page
            .getByText("New baseline required", { exact: true })
            .count(),
          status === "required" ? 1 : 0,
        );
        assert.deepEqual(errors, []);
      } finally {
        await closeFixture(page);
      }
    });
  }

  for (const width of [320, 390, 1440]) {
    for (const errorKind of ["duplicate", "distinct"]) {
      await test(`${width}px baseline card wraps complete status and ${errorKind} errors without clipping`, async () => {
        const { page, errors } = await openFixture(
          { width, height: 1000 },
          false,
          "required",
          errorKind,
        );
        try {
          await page.getByText("Scheduler Settings", { exact: true }).click();
          const card = page.locator(".sp-content-sync-rule");
          await card.getByText(longConsumerId, { exact: true }).waitFor();
          assert.equal(await card.count(), 1);
          assert.equal(
            await card.getByText(longBaselineReason, { exact: true }).count(),
            1,
          );
          assert.equal(
            await card.getByText(distinctRetryError, { exact: true }).count(),
            errorKind === "distinct" ? 1 : 0,
          );
          await card
            .getByText("Baseline verified: 2026-09-06T15:00:00.123Z", {
              exact: true,
            })
            .waitFor();
          await card.getByText("Retry attempt: 12", { exact: true }).waitFor();
          await card
            .getByText("Next retry: 2026-09-06T17:45:12.123Z", { exact: true })
            .waitFor();
          const badge = card
            .locator(".mantine-Badge-label")
            .filter({ hasText: /^baseline stale$/ });
          assert.equal(await badge.textContent(), "baseline stale");
          assert.ok(
            await badge.evaluate(
              (element) => element.scrollWidth <= element.clientWidth + 1,
            ),
            "Complete baseline stale label must fit its badge",
          );
          await card.screenshot({
            path: `/tmp/static-publisher-baseline-${width}-${errorKind}.png`,
          });
          const geometry = await card.evaluate((element) => {
            const box = element.getBoundingClientRect();
            const styles = getComputedStyle(element);
            const left =
              box.left +
              parseFloat(styles.borderLeftWidth) +
              parseFloat(styles.paddingLeft);
            const right =
              box.right -
              parseFloat(styles.borderRightWidth) -
              parseFloat(styles.paddingRight);
            const outside = [];
            for (const child of element.querySelectorAll("*")) {
              const rect = child.getBoundingClientRect();
              if (
                rect.width &&
                (rect.left < left - 1 || rect.right > right + 1)
              ) {
                outside.push({
                  type: child.tagName,
                  text: child.textContent.slice(0, 90),
                  left: rect.left,
                  right: rect.right,
                });
              }
            }
            const walker = document.createTreeWalker(
              element,
              NodeFilter.SHOW_TEXT,
            );
            for (let node = walker.nextNode(); node; node = walker.nextNode()) {
              if (!node.textContent.trim()) continue;
              const range = document.createRange();
              range.selectNodeContents(node);
              for (const rect of range.getClientRects()) {
                if (rect.left < left - 1 || rect.right > right + 1) {
                  outside.push({
                    type: "text",
                    text: node.textContent.slice(0, 90),
                    left: rect.left,
                    right: rect.right,
                  });
                }
              }
            }
            return {
              outside,
              width: element.clientWidth,
              scrollWidth: element.scrollWidth,
            };
          });
          assert.deepEqual(
            geometry.outside,
            [],
            `All card descendants and text must fit the content rail (${width}px)`,
          );
          assert.ok(
            geometry.scrollWidth <= geometry.width + 1,
            "The baseline card must not overflow horizontally",
          );
          assert.ok(
            await page.evaluate(
              () =>
                document.documentElement.scrollWidth <= window.innerWidth + 1,
            ),
            "The page must not overflow horizontally",
          );
          assert.deepEqual(errors, []);
        } finally {
          await closeFixture(page);
        }
      });
    }
  }
} finally {
  await browser.close();
}
