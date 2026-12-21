# Financial write serialization

This protocol protects scheduled-transaction definition writes
([#15](https://github.com/mind2soft/prospera/issues/15)), account deletion,
profile lifecycle, amount-key maintenance, and manual money writes. It does
**not** introduce a new retention policy.

## Root order

When an operation needs several of these roots, acquire the needed set in
this order, with globally ascending IDs within each kind:

1. Financial profiles.
2. Ledgers.
3. Budgets.
4. The account being deleted.
5. Envelopes.
6. Child transaction/assignment/permission rows.

Not every writer needs every root. Manual transaction writers serialize on
their ledger before the envelope and transaction; draft assignment writers
serialize on the budget before the envelope and assignment. A writer must
not acquire a previously missing ledger beneath an envelope/transaction lock.
Envelope permission changes and ownership transfers lock the envelope before
mutating permission rows, serializing them with transaction-note visibility
checks and preserving the envelope-before-child order.

Profile key rotation and pruning lock the profile, **all its ledger roots,
then all its budget roots**, before changing key inventory or locking money
rows. Root queries select IDs in chunks of 500; they do not decrypt amounts.
This prevents key maintenance from holding a transaction row while waiting
for a manual writer's ledger root, and prevents budget-edit inversions.
Envelope key maintenance retains its existing envelope-root protocol and
does not wait for ledger/budget roots.

`Ledger::deleteWithTransactions()` takes the ledger lock itself, even when
called outside the ledger controller. Direct profile resource destruction
takes its profile, ledger, and budget roots before deleting children. Profile
membership removal and ownership transfer take the profile root and re-read
membership/ownership; transfer locks the draft budget before changing its
ownership. Their HTTP callers also recheck permissions beneath that root.
Budget create/clone/publish also reload and reauthorize beneath the profile
root, rather than trusting permission relations loaded before a lock wait.
Empty-profile deletion checks for budgets/ledgers beneath the profile lock,
so a concurrent resource insertion cannot slip between its check and delete.

Currency conversion takes the profile exclusively, rechecks ownership and
the expected currency revision, then takes every ledger and budget root
exclusively (ascending IDs, bounded batches). Only after those roots does it
discover and share-lock the relevant envelopes, including those with an
explicit schedule amount for the profile. Their lock gates template edits,
schedule deletion, and envelope key maintenance. The converter refreshes
the key memo after locking and writes the re-encrypted child amounts before
updating the profile currency/revision, in the same transaction. Amount API
writes check the currency revision under their existing serialization root;
a write that waited through a conversion cannot commit stale-currency input.
Money-bearing reads that combine rows (including Ledger allocation reports and
Dashboard aggregates) hold a profile share lock through JSON serialization.
They check the requesting tab's pinned revision under that same lock, so
converted amounts never enter a cache that still presents the old currency.
The financial overview batch also takes shared locks on its selected envelopes
in ascending ID order before checking grants, and holds them through the scan
and serialization. Envelope share changes therefore cannot commit between the
permission decision and the amount read. The batch takes no ledger or budget
row locks beneath those envelope locks.

## Scheduled transactions

Schedules never record ledger rows
([docs/scheduled-transactions.md](scheduled-transactions.md)), so schedule
writes never take a ledger root. Definition writes are envelope-first, in
one transaction:

1. The profile **shared**, for a profile-scoped amount edit — it protects
   the revision and the key selection.
2. The envelope, **exclusive** (listing reads take it shared) — serialized
   with envelope-key maintenance, ownership transfers and permission
   changes, so the schedule definition and its keys are stable from here on;
   ownership is rechecked on the fresh locked row.
3. The schedule row, **exclusive** — recurrence, reminder fields, scoped
   amount.

Deletion takes the same envelope lock, rechecks ownership on the fresh
locked envelope, then soft-deletes the definition
(`ScheduleDeletion`); no ledger row is involved, so there is no discovery
loop.

The envelope-limit check (one manual recording at a time, see
[notifications](notifications.md)) takes the ledger (shared), the published
budget (shared), then the envelope (shared), before reading amounts and
claiming.

## Account deletion and conditional pruning

Self-service deletion and stale-unverified-account pruning share the same
transaction owner: `DeleteAccount::deleteIf()` (`handle()` is unconditional).
The prune command must not wrap this in an earlier user-first transaction.

`AccountDeletionLocks` establishes the root set before any deletion effect:

1. Discover profile IDs from the account's memberships **and** every
   draft/published budget assignment or active/soft-deleted transaction
   referencing an account-owned envelope. References outside the account's
   memberships are included. Only plaintext metadata/IDs are queried.
2. Lock those profiles, then all their ledgers in global ID order, then all
   their budgets in global ID order. This happens before any envelope,
   transaction, or permission mutation, not one profile at a time during
   deletion.
3. Lock and reload the user; lock all currently owned envelopes in ID order.
4. Rediscover profile references. If any required profile was not locked,
   roll back the entire attempt and restart discovery. Never extend the
   profile/ledger lock set underneath user/envelope locks.

PostgreSQL's parent FK locks prevent new ledger/budget inserts under locked
profiles, and new user-referencing envelopes/memberships/ownership transfers
under the user lock. Envelope locks exclude new assignment/reference writers.
The closure check catches references committed between the discovery and
these barriers. Production PostgreSQL uses **READ COMMITTED**, so rediscovery
sees those commits; this protocol must not be assumed safe under a repeatable
snapshot without adapting that check. SQLite serializes actual writes and
does not provide PostgreSQL row-lock concurrency proofs.

Only after the root set is stable does an optional eligibility callback run
against the **fresh user and fresh resource queries**. Pruning still requires
the existing age, verification, no-envelope, and empty-solo-profile criteria;
none of those retention rules change. A newly verified account or newly
created financial data is not deleted based on the earlier candidate scan.

Root-set expansion has three bounded attempts, each with full rollback.
Database deadlocks use the outer production transaction's three-attempt retry
boundary. Exhaustion fails without partial account deletion or blacklisting.
Both production entry points enter this boundary without pre-acquired roots.
Tests' encompassing fixture transactions are not production entry points.

Invite acceptance follows profile → fresh user → invite, never invite →
profile. Invite creation/replacement locks and reauthorizes the fresh profile
before checking membership or locking previous invites, with whole-transaction
deadlock retries. Reserved completion discovers the union of membership/reservation
profiles, locks those profiles in ID order, then the fresh verified user and
invite. It checks profile-set closure before consuming or granting anything
and retries a changed set from the start. Existing membership profiles must
also be locked before user/default-profile work. Expiry, reservation, email,
membership and verification are rechecked from fresh data after waiting.

## Key freshness after a wait

A row lock does not invalidate `AmountKeyRing`'s request/job memo. A writer
that cached v1 before waiting through rotation/pruning must not encrypt a new
value with cached v1 after its database key row was pruned.

- After obtaining a ledger serialization lock, manual transaction writers
  forget that profile's key memo before encrypted persistence.
- After obtaining a draft-budget serialization lock, assignment writers do
  the same. Budget creation/cloning/publication flush beneath the profile root.
- New ledger creation takes a **profile share lock before preparing the
  INSERT ciphertext**, rechecks management permission, and flushes the memo.
  Waiting only on the INSERT's eventual FK check would be too late.
- Key maintenance flushes beneath its complete root set on every attempt.
- Envelope schedule saves already flush their envelope key memo beneath the
  envelope lock. The limit check flushes the profile key after its ledger
  lock.

Amounts still pass through encrypted Eloquent persistence; this is not
permission to write money in SQL. Internal callers adding new money-writing
paths must acquire the relevant serialization root and refresh key material,
not merely rely on a scoped ring or transaction isolation.

## Verification

`FinancialLockProtocolTest` covers root order, external/pending references,
closure rollback/retry/exhaustion, fresh account metadata, conditional prune
checks, profile ownership/membership, and primed stale-key writes through the
real transaction, ledger, assignment, and budget-clone APIs.

`PostgresFinancialLockProtocolTest` uses a private generated schema in an
explicitly disposable test database. Two independent connections verify
blocked FK insertion/budget mutation, an external reference that survives the
first attempt's rollback and appears in rediscovery, and the actual ledger
deletion method's ledger-before-child order. It runs in the existing
PostgreSQL release gate and skips locally when the driver/server is absent.

`EnvelopeScheduleStorageTest` covers the schedule side of that protocol:
envelope-scoped encryption and lazy key initialization, rollback of a
failed schedule creation with its new key, active schedules blocking
envelope deletion and direction changes, and profile deletion / envelope
transfer never stranding schedule amounts.

```bash
php artisan test --filter='FinancialLockProtocolTest|AccountDeletionTest|UnverifiedAccountsTest|AmountKeyCommandsTest|SharingLifecycleTest|EnvelopeScheduleStorageTest'
composer ci:check
```
