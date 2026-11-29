import { defineConfig } from '@playwright/test';
import base from './playwright.config';

export default defineConfig({
    ...base,
    testDir: './e2e/help-docs',
    testIgnore: [],
    outputDir: './e2e/.out/help-docs',
    timeout: 120_000,
    use: {
        ...base.use,
        actionTimeout: 10_000,
        navigationTimeout: 15_000,
        timezoneId: 'UTC',
        colorScheme: 'light',
        reducedMotion: 'reduce',
        serviceWorkers: 'block',
        deviceScaleFactor: 1,
        screenshot: 'off',
        video: 'off',
    },
});
