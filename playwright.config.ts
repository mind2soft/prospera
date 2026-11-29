import { defineConfig } from '@playwright/test';

// E2E environment isolation
// -------------------------
// The suite NEVER touches the developer's database. `npm run e2e` boots the
// app through e2e/serve.sh, which:
//   1. enforces the isolation rules via e2e/guard-e2e-env.sh: .env.e2e may
//      only point at database/e2e.sqlite (otherwise refused), and a stale
//      .env.e2e (APP_KEY diverged from .env) is re-derived — same
//      APP_KEY/APP_URL → identical signed links and Fortify behaviour;
//   2. refuses to start if port 8000 is taken by a dev `php artisan serve`
//      (stop the dev server before running the suite);
//   3. runs `migrate:fresh` against the e2e database, then serves on :8000.
// Specs seed through `npm run e2e:seed -- <seed>.php` (e2e/seed.sh), which
// sources the same guard and runs the seed with `--env=e2e` against the
// same isolated database.

export default defineConfig({
    testDir: './e2e',
    testIgnore: '**/help-docs/**',
    timeout: 60_000,
    // Every spec's beforeAll reseeds the one shared e2e database
    // (e2e/seed*.php), so parallel workers would destroy each other's fixture
    // state — run all specs serially in a single worker.
    workers: 1,
    webServer: {
        command: 'bash e2e/serve.sh',
        url: 'http://127.0.0.1:8000',
        reuseExistingServer: false,
        // e2e/serve.sh rebuilds the frontend (npm run build) and migrates
        // a fresh database before serving: the boot covers both.
        timeout: 300_000,
    },
    use: {
        baseURL: 'http://localhost:8000',
        trace: 'off',
        screenshot: 'only-on-failure',
        viewport: { width: 1440, height: 900 },
    },
    // Keep the Playwright cleanup from deleting the last documentation run.
    outputDir: './e2e/.out/playwright',
});
