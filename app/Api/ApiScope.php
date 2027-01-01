<?php

declare(strict_types=1);

namespace App\Api;

/**
 * The API key scope vocabulary (issue #148, frozen decision): exactly these
 * eight colon-separated strings — no others exist. Every public API
 * operation requires exactly one scope (the single-scope rule); a key acts
 * as its owner and scopes intersect with, never expand, the owner's
 * existing permissions.
 */
enum ApiScope: string
{
    case TransactionsRead = 'transactions:read';
    case TransactionsWrite = 'transactions:write';
    case EnvelopesRead = 'envelopes:read';
    case EnvelopesWrite = 'envelopes:write';
    case LedgersRead = 'ledgers:read';
    case LedgersWrite = 'ledgers:write';
    case BudgetsRead = 'budgets:read';
    case BudgetsWrite = 'budgets:write';
}
