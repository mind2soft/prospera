#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
source e2e/guard-e2e-env.sh
php e2e/assert-isolated-runtime.php --env=e2e

if [[ -e public/hot || -L public/hot ]]; then
    echo 'Stop the Vite development server before capturing documentation (public/hot exists).' >&2
    exit 1
fi

# Use only loopback and local E2E stores even if the developer uses external
# mail, cache, queue or session services. Do not carry over an SSR endpoint.
export APP_URL=http://localhost:8000 APP_NAME=Prospera
export CACHE_STORE=database DB_CACHE_CONNECTION=sqlite SESSION_DRIVER=database SESSION_CONNECTION=sqlite SESSION_DOMAIN=localhost SESSION_SECURE_COOKIE=false
export QUEUE_CONNECTION=sync MAIL_MAILER=array INERTIA_SSR_ENABLED=false
node node_modules/@playwright/test/cli.js test --config playwright.help-docs.config.ts
node scripts/help-docs.mjs collect
