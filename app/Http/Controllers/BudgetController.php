<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ManagesShares;
use App\Http\Requests\Budget\CloneBudgetRequest;
use App\Http\Requests\Budget\PublishBudgetRequest;
use App\Http\Requests\Budget\StoreBudgetEnvelopeRequest;
use App\Http\Requests\Budget\StoreBudgetRequest;
use App\Http\Requests\Budget\UpdateBudgetEnvelopeRequest;
use App\Jobs\ReconcileScheduleLedgers;
use App\Models\Budget;
use App\Models\BudgetEnvelope;
use App\Models\Envelope;
use App\Models\FinancialProfile;
use App\Models\User;
use App\Security\Amounts\AmountKeyRing;
use App\Services\OnboardingProgress;
use App\Services\ResourcePermissions;
use App\Services\ResourcePermissionService;
use App\Support\ProfileCurrencyRevision;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class BudgetController extends Controller
{
    /** @use ManagesShares<Budget> */
    use ManagesShares;

    public function __construct(
        private readonly ResourcePermissionService $permissionService,
    ) {}

    /**
     * List a profile's budgets, newest first. The current profile is
     * tracked client-side, so callers pass `profile_id`; without it, the
     * budgets of all the caller's profiles are listed.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);

        if ($request->filled('profile_id')) {
            $this->authorizeProfileId((int) $request->query('profile_id'));

            $query = Budget::query()->where('profile_id', (int) $request->query('profile_id'));
        } else {
            $query = Budget::query()->visibleTo($user);
        }

        $budgets = $query
            // Only the caller's share row resolves their permission.
            ->with(['permissions' => fn ($query) => $query->where('user_id', $user->id)])
            ->orderByDesc('created_at')
            ->get()
            // Both branches only return budgets of profiles the caller is a
            // member of, so membership needn't be re-queried per row.
            ->map(fn (Budget $budget) => $this->serializeBudget($budget, $user, isMember: true))
            ->values();

        return response()->json(['budgets' => $budgets]);
    }

    /**
     * Create a new draft budget in the given profile (profile owner only;
     * the creator becomes the budget owner). The profile row is locked so
     * the one-draft-per-profile rule cannot race.
     */
    public function store(StoreBudgetRequest $request): JsonResponse
    {
        $profile = $request->profile();
        $user = $this->currentUser($request);

        return DB::transaction(function () use ($request, $user, $profile): JsonResponse {
            $profile = FinancialProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $this->authorize('manage', $profile);
            ProfileCurrencyRevision::check($request, $profile);
            app(AmountKeyRing::class)->forget($profile->id);

            $this->abortIfDraftExists($profile->id);

            $hasAnyBudget = Budget::query()->where('profile_id', $profile->id)->exists();
            $needsInitialBudget = $profile->initial_budget_created_at === null && ! $hasAnyBudget;
            $onboarding = app(OnboardingProgress::class);

            if ($needsInitialBudget && ! $onboarding->forProfile($profile)['can_create_budget']) {
                throw ValidationException::withMessages([
                    'budget' => __('Record transactions for every envelope and build 30 days of history before creating your first budget.'),
                ]);
            }

            $budget = Budget::create([
                'profile_id' => $profile->id,
                'effective_year' => 0,
                'effective_month' => 0,
            ]);

            $budget->permissions()->create([
                'user_id' => $user->id,
                'permission' => ResourcePermissions::OWNER,
            ]);

            if ($needsInitialBudget) {
                $amounts = $onboarding->initialBudgetAmounts($profile);
                $budget->envelopes()->createMany($amounts->map(
                    fn (int $amount, int|string $envelopeId): array => [
                        'envelope_id' => (int) $envelopeId,
                        'amount' => $amount,
                        'type' => BudgetEnvelope::TYPE_VARIABLE,
                    ],
                )->values()->all());
            }

            return response()->json(['budget' => $this->serializeDetail($budget, $user)], 201);
        });
    }

    /**
     * Budget detail with envelopes and shares.
     */
    public function show(Request $request, Budget $budget): JsonResponse
    {
        $this->authorize('view', $budget);

        return ProfileCurrencyRevision::snapshot($request, $budget->profile_id, fn () => response()->json([
            'budget' => $this->serializeDetail($budget, $this->currentUser($request)),
        ]));
    }

    /**
     * Publish a draft budget: stamps the current month and replaces any
     * previously published budget for the same month (the replaced budget is
     * deleted with its shares and assignments). The profile row is locked so
     * the one-published-per-month replacement cannot race. Publishing
     * replaces profile-wide data, so it requires both budget ownership and
     * profile ownership.
     */
    public function publish(PublishBudgetRequest $request, Budget $budget): JsonResponse
    {
        // The current month is the user's, not the server's (UTC): near a
        // month boundary they differ, and publishing replaces — deletes —
        // the published budget of the stamped month.
        $today = $request->calendar()->today();

        $validated = $request->validated();
        $user = $this->currentUser($request);

        // The client may state the month it means to publish for: a
        // mismatch (e.g. a dialog left open across midnight) is refused
        // rather than replacing another month's budget.
        if (isset($validated['month']) && $validated['month'] !== $today->format('Y-m')) {
            throw ValidationException::withMessages([
                'month' => __('Budgets can only be published for the current month (:month).', [
                    'month' => $today->format('Y-m'),
                ]),
            ]);
        }

        $year = $today->year;
        $month = $today->month;

        return DB::transaction(function () use ($request, $user, $budget, $year, $month): JsonResponse {
            $profile = FinancialProfile::query()->whereKey($budget->profile_id)->lockForUpdate()->firstOrFail();
            app(AmountKeyRing::class)->forget($budget->profile_id);

            $budget = Budget::query()->whereKey($budget->id)->lockForUpdate()->firstOrFail();
            $this->authorize('publish', $budget);
            ProfileCurrencyRevision::check($request, $profile);

            // Re-checked under the lock: a concurrent publish (double click)
            // must not run twice.
            if (! $budget->isDraft()) {
                throw ValidationException::withMessages([
                    'budget' => __('This budget is already published.'),
                ]);
            }

            Budget::query()
                ->where('profile_id', $budget->profile_id)
                ->where('effective_year', $year)
                ->where('effective_month', $month)
                ->whereKeyNot($budget->id)
                ->get()
                ->each(fn (Budget $existing) => $existing->delete());

            $budget->update([
                'published_at' => now(),
                'effective_year' => $year,
                'effective_month' => $month,
            ]);

            // New (or replaced) coverage: reconcile the profile's open
            // ledgers in full once committed (docs/scheduled-transactions.md).
            dispatch(ReconcileScheduleLedgers::forProfile($budget->profile_id));

            return response()->json(['budget' => $this->serializeDetail($budget, $user)]);
        });
    }

    /**
     * Clone a published budget into a new draft (profile owner only — the
     * draft occupies the profile's single draft slot).
     */
    public function clone(CloneBudgetRequest $request, Budget $budget): JsonResponse
    {
        $user = $this->currentUser($request);

        return DB::transaction(function () use ($request, $user, $budget): JsonResponse {
            $profile = FinancialProfile::query()->whereKey($budget->profile_id)->lockForUpdate()->firstOrFail();
            app(AmountKeyRing::class)->forget($budget->profile_id);
            $budget = Budget::query()->whereKey($budget->id)->sharedLock()->firstOrFail();
            $this->authorize('clone', $budget);
            ProfileCurrencyRevision::check($request, $profile);
            if ($budget->isDraft()) {
                throw ValidationException::withMessages(['budget' => __('Only published budgets can be cloned.')]);
            }

            $this->abortIfDraftExists($budget->profile_id);

            $draft = Budget::create([
                'profile_id' => $budget->profile_id,
                'effective_year' => 0,
                'effective_month' => 0,
            ]);

            $draft->permissions()->create([
                'user_id' => $user->id,
                'permission' => ResourcePermissions::OWNER,
            ]);

            $budget->load('envelopes');

            $draft->envelopes()->createMany(
                $budget->envelopes
                    ->map(fn (BudgetEnvelope $envelope) => [
                        'envelope_id' => $envelope->envelope_id,
                        'amount' => $envelope->amount,
                        'type' => $envelope->type,
                    ])
                    ->all()
            );

            return response()->json(['budget' => $this->serializeDetail($draft, $user)], 201);
        });
    }

    /**
     * Delete a budget (cascades its shares and envelope assignments).
     */
    public function destroy(Budget $budget): JsonResponse
    {
        $this->authorize('delete', $budget);

        DB::transaction(function () use ($budget): void {
            $locked = Budget::query()->whereKey($budget->id)->lockForUpdate()->first();
            $locked?->delete();

            // Removed coverage: its generated rows leave the open ledgers
            // (dispatched after commit).
            if ($locked !== null && ! $locked->isDraft()) {
                dispatch(ReconcileScheduleLedgers::forProfile($locked->profile_id));
            }
        });

        return response()->json(status: 204);
    }

    /**
     * Assign an envelope to a draft budget. The caller needs contributor+
     * permission on the envelope (their own, or shared with them as
     * contributor); metadata-only envelopes cannot be assigned.
     */
    public function addEnvelope(StoreBudgetEnvelopeRequest $request, Budget $budget): JsonResponse
    {
        $validated = $request->validated();
        $user = $this->currentUser($request);

        $envelope = Envelope::query()->find((int) $validated['envelope_id']);

        if ($envelope === null || $user->cannot('use', $envelope)) {
            throw ValidationException::withMessages([
                'envelope_id' => __('This envelope is not available.'),
            ]);
        }

        $duplicate = fn (): ValidationException => ValidationException::withMessages([
            'envelope_id' => __('This envelope is already assigned to the budget.'),
        ]);

        $assignment = DB::transaction(function () use ($request, $budget, $envelope, $validated, $duplicate): BudgetEnvelope {
            $this->lockDraft($budget);
            ProfileCurrencyRevision::checkForProfileId($request, $budget->profile_id);

            if ($budget->envelopes()->where('envelope_id', $envelope->id)->exists()) {
                throw $duplicate();
            }

            // Sign from the direction read under a shared lock: a concurrent
            // direction change cannot slip in between (docs/envelope.md).
            $direction = Envelope::query()->whereKey($envelope->id)->sharedLock()->firstOrFail();

            try {
                return $budget->envelopes()->create([
                    'envelope_id' => $envelope->id,
                    'amount' => $direction->signedAmount($validated['amount']),
                    'type' => $validated['type'],
                ]);
            } catch (UniqueConstraintViolationException) {
                // A concurrent add won the race past the check above.
                throw $duplicate();
            }
        });

        return response()->json([
            'envelope' => $this->serializeEnvelope($assignment->load('envelope')),
        ], 201);
    }

    /**
     * Update the amount (and type) of an assigned envelope.
     */
    public function updateEnvelope(UpdateBudgetEnvelopeRequest $request, Budget $budget, int $envelopeId): JsonResponse
    {
        $validated = $request->validated();

        $assignment = DB::transaction(function () use ($request, $budget, $envelopeId, $validated): BudgetEnvelope {
            $this->lockDraft($budget);
            ProfileCurrencyRevision::checkForProfileId($request, $budget->profile_id);

            $assignment = $budget->envelopes()
                ->with('envelope')
                ->where('envelope_id', $envelopeId)
                ->firstOrFail();

            // Compare-and-write: two tabs (or a stale autosave racing a newer
            // edit) must not apply an older amount over a newer one. The
            // first writer wins; every other writer is refused with the
            // current data so it can reconcile instead of silently
            // overwriting (docs/ledger.md, last-write-wins is not enough).
            if ($assignment->revision !== $validated['expected_revision']) {
                throw new HttpResponseException(response()->json([
                    'message' => __('This amount was changed elsewhere while you were editing. Reload the budget to see the latest amounts.'),
                    'envelope' => $this->serializeEnvelope($assignment),
                ], 409));
            }

            // Sign from the owner envelope's direction; the assignment's
            // envelope_id FK restricts deletes, so a persisted assignment
            // always has its envelope — a missing one is an invariant
            // breach (the same convention as sharedResource()).
            $envelope = $assignment->envelope;

            if ($envelope === null) {
                throw new LogicException('The envelope assignment has no envelope.');
            }

            $assignment->update([
                'amount' => $envelope->signedAmount($validated['amount']),
                'type' => $validated['type'] ?? $assignment->type,
            ]);
            $assignment->increment('revision');

            // Re-read with the envelope relation (fresh display data); the
            // row itself was just written above, so fall back to it if a
            // concurrent delete somehow intervened.
            return $assignment->fresh('envelope') ?? $assignment;
        });

        return response()->json([
            'envelope' => $this->serializeEnvelope($assignment),
        ]);
    }

    /**
     * Remove an envelope assignment from a draft budget.
     */
    public function removeEnvelope(Budget $budget, int $envelopeId): JsonResponse
    {
        $this->authorize('update', $budget);
        $budget->ensureDraft();

        DB::transaction(function () use ($budget, $envelopeId): void {
            $this->lockDraft($budget);

            $budget->envelopes()
                ->where('envelope_id', $envelopeId)
                ->firstOrFail()
                ->delete();
        });

        return response()->json(status: 204);
    }

    protected function sharedResource(Model $resource): Budget
    {
        if (! $resource instanceof Budget) {
            throw new LogicException('The share routes of this controller must bind a budget.');
        }

        return $resource;
    }

    /**
     * @return array{string, string}
     */
    protected function shareTable(): array
    {
        return ['budget_permissions', 'budget_id'];
    }

    protected function viewSharesAbility(): string
    {
        return 'view';
    }

    /**
     * The profile's members with their permission on the budget.
     *
     * @param  Budget  $resource
     * @return array<int, array<string, int|string|bool>>
     */
    protected function shareList(Model $resource, User $caller): array
    {
        [$table, $column] = $this->shareTable();

        return $this->permissionService->profilePermissions($resource->profile, $table, $column, $resource->id);
    }

    /**
     * @param  Budget  $resource
     */
    protected function shareTarget(Model $resource, int $userId): User
    {
        return $this->permissionService->profileMember($resource->profile, $userId);
    }

    protected function alreadySharedMessage(): string
    {
        return __('This budget is already shared with this user.');
    }

    /**
     * Transfer ownership to a member; the previous owner becomes a
     * contributor. A draft only ever belongs to the profile owner
     * (docs/budget.md — Ownership): publishing needs both ownerships and
     * the draft holds the profile's single draft slot, so a draft handed to
     * a collaborator could be neither published nor replaced.
     *
     * @param  Budget  $resource
     * @return array<string, mixed>
     */
    protected function transferOwnershipOf(Model $resource, User $caller, int $userId): array
    {
        $target = $this->permissionService->ensureNotOwner(
            $this->permissionService->profileMember($resource->profile, $userId),
            $caller,
            __('You already own this budget.'),
        );

        if ($resource->isDraft() && ! $resource->profile->isOwner($target)) {
            throw ValidationException::withMessages([
                'user_id' => __('A draft budget can only be owned by the profile owner.'),
            ]);
        }

        $resource->transferOwnershipTo($target);

        return ['budget' => $this->serializeBudget($resource->refresh(), $caller)];
    }

    /**
     * Lock the budget row and re-check it is still a draft, inside the
     * caller's transaction: the route-bound model was read without a lock,
     * so a concurrent publish may have committed since (publishing locks
     * the same row).
     */
    private function lockDraft(Budget $budget): void
    {
        $budget = Budget::query()->whereKey($budget->id)->lockForUpdate()->firstOrFail();
        $this->authorize('update', $budget);
        $budget->ensureDraft();
        app(AmountKeyRing::class)->forget($budget->profile_id);
    }

    private function abortIfDraftExists(int $profileId): void
    {
        $exists = Budget::query()
            ->where('profile_id', $profileId)
            ->whereNull('published_at')
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'budget' => __('This profile already has a draft budget. Publish it before creating a new one.'),
            ]);
        }
    }

    /**
     * Full budget payload with envelopes and shares, as consumed by the
     * frontend's `BudgetDetail` type.
     *
     * @return array<string, array<int|string, array<string, bool|int|string|null>>|int|string|null>
     */
    private function serializeDetail(Budget $budget, User $user): array
    {
        $budget->loadMissing('envelopes.envelope');

        return [
            ...$this->serializeBudget($budget, $user),
            'envelopes' => $budget->envelopes
                ->map(fn (BudgetEnvelope $envelope) => $this->serializeEnvelope($envelope))
                ->values()
                ->all(),
            'shares' => $this->permissionService->profilePermissions($budget->profile, 'budget_permissions', 'budget_id', $budget->id),
        ];
    }

    /**
     * @return array<string, string|int|null>
     */
    private function serializeBudget(Budget $budget, User $user, ?bool $isMember = null): array
    {
        return [
            'id' => $budget->id,
            'profile_id' => $budget->profile_id,
            'effective_year' => $budget->effective_year,
            'effective_month' => $budget->effective_month,
            'published_at' => $budget->published_at?->toISOString(),
            'created_at' => $budget->created_at?->toISOString(),
            'permission' => $budget->permissionFor($user, $isMember),
        ];
    }

    /**
     * @return array<string, string|int>
     */
    private function serializeEnvelope(BudgetEnvelope $assignment): array
    {
        $envelope = $assignment->envelope;

        // The envelope_id FK restricts deletes: a persisted assignment
        // always has its envelope.
        if ($envelope === null) {
            throw new LogicException('The envelope assignment has no envelope.');
        }

        return [
            'envelope_id' => $assignment->envelope_id,
            'name' => $envelope->name,
            'color' => $envelope->color,
            'direction' => $envelope->type,
            'amount' => $assignment->amount,
            'type' => $assignment->type,
            'revision' => $assignment->revision,
        ];
    }
}
