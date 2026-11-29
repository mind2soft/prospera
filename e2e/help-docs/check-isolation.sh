#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
source e2e/guard-e2e-env.sh

refuses() {
    local output
    if output=$(env "$@" php e2e/assert-isolated-runtime.php --env=e2e 2>&1) ||
        [[ $output != *'Refusing to run outside the isolated E2E SQLite environment.'* ]]; then
        echo 'The runtime guard did not reject an unsafe configuration.' >&2
        exit 1
    fi
}

php e2e/assert-isolated-runtime.php --env=e2e
env DB_DATABASE="$(pwd -P)/$E2E_DATABASE" php e2e/assert-isolated-runtime.php --env=e2e
refuses APP_ENV=production
refuses DB_CONNECTION=pgsql
refuses DB_DATABASE=database/database.sqlite
refuses DB_URL=sqlite:///unused.sqlite
refuses DB_FOREIGN_KEYS=false

# Two starts must not both get past the pre-build phase, even before either
# has bound the port.
(
    flock -n 9
    if output=$(bash e2e/serve.sh 2>&1) || [[ $output != *'Another E2E server is starting or running'* ]]; then
        echo 'The E2E server did not refuse to start while the workspace was locked.' >&2
        exit 1
    fi
) 9< .
