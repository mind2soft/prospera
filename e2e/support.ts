import { execSync } from 'node:child_process';
import { expect, type Page } from '@playwright/test';

export const PASSWORD = 'Password!234';

// Browser-level signals that a page did NOT render correctly:
//   - uncaught exceptions (broken JS, crashed render functions)
//   - console errors of any kind
//   - Vue dev warnings about hydration mismatches or i18n message
//     compilation (only emitted when assets were built in dev mode, but
//     free to keep watching for)
const RENDER_NOISE = [
    /\[Vue warn\]/,
    /Hydration .* mismatch/i,
    /Message compilation error/,
    /Invalid linked format/,
];

type Violation = { kind: 'console' | 'pageerror'; text: string };

export function watchForRenderErrors(page: Page): Violation[] {
    const violations: Violation[] = [];

    page.on('console', (msg) => {
        if (
            msg.type() === 'error' ||
            RENDER_NOISE.some((re) => re.test(msg.text()))
        ) {
            violations.push({ kind: 'console', text: msg.text() });
        }
    });
    page.on('pageerror', (error) => {
        violations.push({ kind: 'pageerror', text: String(error) });
    });

    return violations;
}

export async function expectNoViolations(
    violations: Violation[],
    pageLabel: string,
): Promise<void> {
    const summary = violations.map((v) => `[${v.kind}] ${v.text}`).join('\n\n');

    expect(summary, `${pageLabel} rendered with browser errors`).toBe('');
}

/** Seeds the isolated e2e database (see e2e/seed.sh). */
export function seed(...files: string[]): void {
    for (const file of files) {
        execSync(`npm run e2e:seed -- ${file}`, { cwd: '.' });
    }
}

/**
 * Runs the queued jobs of the isolated e2e environment (its queue is
 * `database` and no worker runs), e.g. the after-commit envelope-limit
 * check, schedule-satisfaction reset and notification mails. Returns once
 * the queue is empty.
 */
export function drainQueue(): void {
    execSync(
        "bash -ec 'source e2e/guard-e2e-env.sh; php artisan queue:work --env=e2e --stop-when-empty'",
        { cwd: '.' },
    );
}

export async function login(
    page: Page,
    email = 'playwright@example.com',
): Promise<void> {
    // Reset Fortify's login rate limiter (5/min per email+IP).
    execSync('php artisan cache:clear --env=e2e', { cwd: '.' });
    await page.goto('/login');
    await page.locator('input[name="email"]').fill(email);
    await page.locator('input[name="password"]').fill(PASSWORD);
    await page.locator('[data-test="login-button"]').click();
    await page.waitForURL((url) => !url.pathname.endsWith('/login'));
    // Let the landing page (usually the dashboard) finish its API calls: a
    // request of it still being served after the spec's next navigation
    // would consume a one-time session flash meant for that page.
    await page.waitForLoadState('networkidle');
}
