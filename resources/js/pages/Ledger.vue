<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, ref, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import Heading from '@/components/Heading.vue';
import HelpLink from '@/components/HelpLink.vue';
import Icon from '@/components/Icon.vue';
import CreateLedgerDialog from '@/components/Ledger/CreateLedgerDialog.vue';
import LedgerSelector from '@/components/Ledger/LedgerSelector.vue';
import TransactionForm from '@/components/Ledger/TransactionForm.vue';
import TransactionMonthNav from '@/components/Ledger/TransactionMonthNav.vue';
import TransactionTable from '@/components/Ledger/TransactionTable.vue';
import LedgerLoadingScreen from '@/components/Loading/LedgerLoadingScreen.vue';
import EnvelopeSlotMeter from '@/components/onboarding/EnvelopeSlotMeter.vue';
import LedgerPeriodIllustration from '@/components/onboarding/illustrations/LedgerPeriodIllustration.vue';
import MilestoneDialog from '@/components/onboarding/MilestoneDialog.vue';
import OnboardingIllustration from '@/components/onboarding/OnboardingIllustration.vue';
import SetupJourneyBar from '@/components/onboarding/SetupJourneyBar.vue';
import TeachingEmptyState from '@/components/onboarding/TeachingEmptyState.vue';
import QueryErrorState from '@/components/QueryErrorState.vue';
import ShareDrawer from '@/components/share/ShareDrawer.vue';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useBudgets } from '@/composables/budgetQueries';
import { useEnvelopeOptions } from '@/composables/envelopeQueries';
import {
    useAddTransaction,
    useBatchUpdateTransactions,
    useCloseLedger,
    useCreateLedger,
    useDeleteLedger,
    useDeleteTransaction,
    useLedgerShares,
    useLedgers,
    useLedgerTransactions,
    useRemoveLedgerShare,
    useReopenLedger,
    useRestoreTransaction,
    useSetLedgerShare,
    useTransferLedgerOwnership,
} from '@/composables/ledgerQueries';
import { useOnboardingProgress } from '@/composables/onboardingQueries';
import { useCurrentProfile } from '@/composables/useCurrentProfile';
import { useLocale } from '@/composables/useLocale';
import { useOnboardingJourney } from '@/composables/useOnboardingJourney';
import { useOnceFlag } from '@/composables/useOnceFlag';
import { ApiError, errorMessage } from '@/lib/api';
import { calendarDate, formatCalendarDate, parseMonth } from '@/lib/calendar';
import { focusAnchor, stripDeepLink } from '@/lib/focusAnchor';
import {
    type AddTransactionInput,
    type CreateLedgerInput,
    type PickerEnvelope,
    TRANSACTION_BATCH_LIMIT,
    type TransactionChanges,
    type TransactionUpdateFailure,
} from '@/lib/ledgerApi';
import { canUpdateTransaction } from '@/lib/transactionPermissions';
import { envelopes as envelopesRoute, ledger as ledgerRoute } from '@/routes';
import type { ResourcePermission } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'ledger.title', href: ledgerRoute() }],
    },
});

const { t } = useI18n();
const { locale } = useLocale();

// --- state -----------------------------------------------------------------
const isoToday = (): string => calendarDate();
const isoDate = calendarDate;

const viewMonth = ref(`${isoToday().slice(0, 8)}01`); // first day of current month
const firstOfMonth = (date: string) => `${date.slice(0, 8)}01`;

const monthRange = computed(() => {
    const [year, month] = parseMonth(viewMonth.value);
    const first = new Date(year, month - 1, 1);
    const last = new Date(year, month, 0);
    return { from: calendarDate(first), to: calendarDate(last) };
});

const navigateMonth = (step: -1 | 1) => {
    const active = ledger.value;
    if (!active) return;
    const [year, month] = parseMonth(viewMonth.value);
    const nextMonth = calendarDate(new Date(year, month - 1 + step, 1));
    if (
        nextMonth >= firstOfMonth(active.start_date) &&
        nextMonth <= firstOfMonth(active.end_date)
    ) {
        viewMonth.value = nextMonth;
    }
};

// --- ledgers ---------------------------------------------------------------
const ledgersQuery = useLedgers();
const ledgers = computed(() => ledgersQuery.data.value ?? []);

const selectedLedgerId = ref<number | null>(null);
const ledgerId = computed(
    () => selectedLedgerId.value ?? ledgers.value[0]?.id ?? null,
);

watch(
    ledgers,
    (list) => {
        if (
            selectedLedgerId.value !== null &&
            list.some((l) => l.id === selectedLedgerId.value)
        ) {
            return;
        }
        selectedLedgerId.value = list[0]?.id ?? null;
    },
    { immediate: true },
);

const ledger = computed(
    () => ledgers.value.find((l) => l.id === ledgerId.value) ?? null,
);
const isClosed = computed(() => ledger.value?.status === 'closed');
const ledgerPermission = computed(() => ledger.value?.permission ?? null);
const defaultDate = computed(() => {
    const today = isoToday();
    const active = ledger.value;
    if (!active) return today;
    if (today < active.start_date) return active.start_date;
    if (today > active.end_date) return active.end_date;
    return today;
});
const nextLedgerPeriod = computed(() => {
    const previous = ledger.value;
    if (previous?.status !== 'closed') {
        return null;
    }

    const [startYear, startMonth] = previous.start_date
        .slice(0, 7)
        .split('-')
        .map(Number);
    const [endYear, endMonth] = previous.end_date
        .slice(0, 7)
        .split('-')
        .map(Number);
    const monthSpan = (endYear - startYear) * 12 + endMonth - startMonth;
    const [previousEndYear, previousEndMonth, previousEndDay] =
        previous.end_date.split('-').map(Number);
    const nextStart = new Date(
        previousEndYear,
        previousEndMonth - 1,
        previousEndDay + 1,
    );
    const nextEnd = new Date(
        nextStart.getFullYear(),
        nextStart.getMonth() + monthSpan + 1,
        0,
    );

    return { startDate: isoDate(nextStart), endDate: isoDate(nextEnd) };
});

// Point the table at the default entry date's month:
// today while the ledger is open, its first day when it opens in the future,
// and its last day once it has ended (issue #2).
watch(
    ledgerId,
    () => {
        viewMonth.value = firstOfMonth(defaultDate.value);
    },
    { immediate: true },
);

const transactionsQuery = useLedgerTransactions(
    ledgerId,
    computed(() => ledger.value?.profile_id ?? null),
    computed(() => monthRange.value.from),
    computed(() => monthRange.value.to),
);
// Never show a cached snapshot as current after a refresh fails (it could
// also contain values the requester is no longer allowed to see).
const transactions = computed(() =>
    transactionsQuery.isError.value ? [] : (transactionsQuery.data.value ?? []),
);

// --- envelope context -------------------------------------------------------
const budgetsQuery = useBudgets();
const envelopesQuery = useEnvelopeOptions();
const onboardingQuery = useOnboardingProgress();
const onboarding = computed(() => onboardingQuery.data.value);
const budgetReadyDialogOpen = ref(false);
const awaitingBudgetReadiness = ref(false);

/**
 * The transaction picker: every envelope on which the current user is owner
 * or contributor (docs/ledger.md — adding a transaction). No budget is
 * required — budgets are only needed for reporting.
 */
const pickerEnvelopes = computed<PickerEnvelope[]>(() =>
    (envelopesQuery.data.value ?? [])
        .filter(
            (option) =>
                option.permission === 'owner' ||
                option.permission === 'contributor',
        )
        .map((option) => ({
            envelope_id: option.id,
            name: option.name,
            color: option.color,
            direction: option.direction,
        })),
);

const meId = computed(() => usePage().props.auth.user.id);

const mayAddTransactions = computed(() => {
    const permission = ledgerPermission.value;
    if (permission === 'owner') {
        return true;
    }
    return permission === 'contributor' && pickerEnvelopes.value.length > 0;
});

const canAddTransaction = computed(
    () => !isClosed.value && ledger.value !== null && mayAddTransactions.value,
);

const selectedIds = ref(new Set<number>());
const editableIds = computed(
    () =>
        new Set(
            transactions.value
                .filter(
                    (row) =>
                        row.ledger_id === ledgerId.value &&
                        row.event_at >= monthRange.value.from &&
                        row.event_at <= monthRange.value.to &&
                        canUpdateTransaction(
                            row,
                            ledgerPermission.value,
                            meId.value,
                            !isClosed.value,
                        ),
                )
                .map((row) => row.id),
        ),
);
const selectedRows = computed(() =>
    transactions.value.filter(
        (row) => selectedIds.value.has(row.id) && editableIds.value.has(row.id),
    ),
);
const selectionFull = computed(
    () => selectedRows.value.length >= TRANSACTION_BATCH_LIMIT,
);

type BatchFeedback =
    | { error: string }
    | {
          updated: number;
          failures: {
              id: number;
              label: string;
              code: TransactionUpdateFailure;
          }[];
      };
const batchFeedback = ref<
    (BatchFeedback & { ledgerId: number; month: string }) | null
>(null);
const feedbackInView = computed(
    () =>
        batchFeedback.value?.ledgerId === ledgerId.value &&
        batchFeedback.value?.month === viewMonth.value,
);
const feedbackLedger = computed(() =>
    ledgers.value.find((l) => l.id === batchFeedback.value?.ledgerId),
);
const feedbackMonthLabel = computed(() =>
    batchFeedback.value
        ? formatCalendarDate(batchFeedback.value.month, locale.value, {
              month: 'long',
              year: 'numeric',
          })
        : '',
);
watch(
    [ledgerId, viewMonth],
    () => {
        selectedIds.value = new Set();
    },
    { flush: 'sync' },
);

watch(editableIds, (ids) => {
    for (const id of selectedIds.value) {
        if (!ids.has(id)) selectedIds.value.delete(id);
    }
});

// --- mutations -------------------------------------------------------------
const {
    currentProfile,
    isPending: isPendingCurrentProfile,
    isError: isErrorCurrentProfile,
    refetch: refetchProfiles,
} = useCurrentProfile();
const isProfileOwner = computed(() => currentProfile.value?.is_owner === true);
const currency = computed(() => currentProfile.value?.currency ?? '');
const setupAllowsLedger = computed(
    () => onboarding.value?.can_create_ledger === true,
);

const { journey } = useOnboardingJourney();
const budgetReadyMilestone = useOnceFlag(() =>
    currentProfile.value
        ? `prospera.onboarding.budget-ready.${currentProfile.value.id}`
        : null,
);

/**
 * The budget-ready milestone: right after the transaction that unlocks it,
 * or on load when the 30 days passed while the user was away.
 */
const maybeCelebrateBudget = (): void => {
    const j = journey.value;
    if (
        j === null ||
        !budgetReadyMilestone.loaded.value ||
        budgetReadyMilestone.seen.value ||
        j.current !== 'budget' ||
        !j.canCreateBudget
    ) {
        return;
    }
    budgetReadyMilestone.markSeen();
    budgetReadyDialogOpen.value = true;
};

watch(
    () => onboarding.value?.can_create_budget,
    (ready) => {
        if (!ready || !awaitingBudgetReadiness.value) {
            return;
        }
        awaitingBudgetReadiness.value = false;
        maybeCelebrateBudget();
    },
);

watch(
    () => [journey.value?.current, budgetReadyMilestone.loaded.value] as const,
    () => maybeCelebrateBudget(),
    { immediate: true },
);

// "No data yet, no error" — unlike `isLoading`, this state is identical
// between the SSR render and the client's hydration pass, so the skeleton
// and content branches cannot diverge (see composables/query.ts).
const waitingForData = computed(
    () =>
        !ledgersLoadFailed.value &&
        (isPendingCurrentProfile.value || ledgersQuery.isPending.value),
);

/** The ledger list failed to load (directly, or through the profile list). */
const ledgersLoadFailed = computed(
    () =>
        ledgersQuery.data.value === undefined &&
        (isErrorCurrentProfile.value || ledgersQuery.isError.value),
);

const retryLedgers = (): void => {
    void (isErrorCurrentProfile.value
        ? refetchProfiles()
        : ledgersQuery.refetch());
};

const createLedger = useCreateLedger();
const closeLedger = useCloseLedger();
const reopenLedger = useReopenLedger();
const deleteLedger = useDeleteLedger();
const addTransaction = useAddTransaction();
const batchUpdate = useBatchUpdateTransactions();
const transactionPending = computed(
    () => addTransaction.isPending.value || batchUpdate.isPending.value,
);
const deleteTransaction = useDeleteTransaction(ledgerId);
const restoreTransaction = useRestoreTransaction({
    onSuccess: () => toast.success(t('ledger.toast.transactionRestored')),
    // A toast kept open (hovered, hidden tab) can outlive the server's undo
    // window: once purged, the entry is gone (404).
    onError: (e) =>
        e instanceof ApiError && e.status === 404
            ? toast.error(t('ledger.error.restoreExpired'))
            : fail(e),
});
const setLedgerShare = useSetLedgerShare();
const removeLedgerShare = useRemoveLedgerShare();
const transferLedgerOwnership = useTransferLedgerOwnership();

// --- share drawer ----------------------------------------------------------
const showShare = ref(false);

const sharesQuery = useLedgerShares(
    ledgerId,
    computed(() => showShare.value),
);
const shareMembers = computed(() => sharesQuery.data.value ?? []);

const onSetSharePermission = (
    userId: number,
    permission: ResourcePermission,
) => {
    const id = ledgerId.value;
    if (id === null) {
        return;
    }
    setLedgerShare.mutate(
        { ledgerId: id, userId, permission },
        {
            onSuccess: () => toast.success(t('ledger.toast.accessUpdated')),
            onError: fail,
        },
    );
};

const onRevokeShare = (userId: number) => {
    const id = ledgerId.value;
    if (id === null) {
        return;
    }
    removeLedgerShare.mutate(
        { ledgerId: id, userId },
        {
            onSuccess: () => toast.success(t('ledger.toast.accessRevoked')),
            onError: fail,
        },
    );
};

const onTransferOwnership = (userId: number) => {
    const id = ledgerId.value;
    if (id === null) {
        return;
    }
    transferLedgerOwnership.mutate(
        { ledgerId: id, userId },
        {
            onSuccess: () =>
                toast.success(t('ledger.toast.ownershipTransferred')),
            onError: fail,
        },
    );
};

const fail = (e: unknown) => {
    toast.error(errorMessage(e, t('ledger.error.generic')));
};

const showCreate = ref(false);
const showDelete = ref(false);
const creatingNextLedger = ref(false);

const onCreateNext = () => {
    if (isProfileOwner.value && nextLedgerPeriod.value !== null) {
        creatingNextLedger.value = true;
        showCreate.value = true;
    }
};

const onCreateDialogOpenChange = (open: boolean) => {
    showCreate.value = open;
    if (!open) {
        creatingNextLedger.value = false;
    }
};

// Deep links (docs/onboarding.md): ?create=1 opens the create dialog once
// setup allows it; #add-transaction focuses the transaction form.
const pendingCreate = ref(false);
const pendingFocus = ref(false);

onMounted(() => {
    const url = usePage().url;
    pendingCreate.value = /[?&]create=1(?:&|#|$)/.test(url);
    pendingFocus.value = window.location.hash === '#add-transaction';
    if (pendingCreate.value || pendingFocus.value) {
        stripDeepLink();
    }
});

watch(
    () =>
        [
            pendingCreate.value,
            isProfileOwner.value,
            setupAllowsLedger.value,
        ] as const,
    ([pending, owner, allowed]) => {
        if (pending && owner && allowed) {
            pendingCreate.value = false;
            showCreate.value = true;
        }
    },
);

const onCreate = (input: Omit<CreateLedgerInput, 'profile_id'>) => {
    createLedger.mutate(input, {
        onSuccess: (data) => {
            showCreate.value = false;
            creatingNextLedger.value = false;
            selectedLedgerId.value = data.ledger.id;
            toast.success(t('ledger.toast.ledgerCreated'));
        },
        onError: fail,
    });
};

const onClose = () => {
    if (ledgerId.value === null) {
        return;
    }
    closeLedger.mutate(ledgerId.value, {
        onSuccess: () => toast.success(t('ledger.toast.ledgerClosed')),
        onError: fail,
    });
};

const onReopen = () => {
    if (ledgerId.value === null) {
        return;
    }
    reopenLedger.mutate(ledgerId.value, {
        onSuccess: () => toast.success(t('ledger.toast.ledgerReopened')),
        onError: fail,
    });
};

const onDelete = () => {
    if (ledgerId.value === null) {
        return;
    }
    const id = ledgerId.value;
    deleteLedger.mutate(id, {
        onSuccess: () => {
            showDelete.value = false;
            toast.success(t('ledger.toast.ledgerDeleted'));
        },
        onError: fail,
    });
};

const transactionForm =
    useTemplateRef<InstanceType<typeof TransactionForm>>('transactionForm');

watch(
    () => [pendingFocus.value, transactionForm.value] as const,
    async ([pending, form]) => {
        if (pending && form) {
            pendingFocus.value = false;
            await nextTick();
            focusAnchor('add-transaction');
        }
    },
);

/** First-run hint in the empty month while the 30-day clock hasn't started. */
const firstTransactionHint = computed(() =>
    journey.value?.current === 'challenge' && !journey.value.challenge.started
        ? t('ledger.empty.firstTransaction')
        : undefined,
);

const onAddTransaction = (input: AddTransactionInput) => {
    const active = ledger.value;
    if (!active || transactionPending.value || !canAddTransaction.value) {
        return;
    }
    awaitingBudgetReadiness.value =
        (budgetsQuery.data.value?.length ?? 0) === 0 &&
        onboarding.value?.can_create_budget === false;
    addTransaction.mutate(
        { ledgerId: active.id, profileId: active.profile_id, input },
        {
            onSuccess: () => {
                if (ledgerId.value === active.id)
                    transactionForm.value?.resetAfterAdd();
                toast.success(
                    firstOfMonth(input.event_at) === viewMonth.value &&
                        ledgerId.value === active.id
                        ? t('ledger.toast.transactionAdded')
                        : t('ledger.toast.transactionAddedOn', {
                              date: dateLabel(input.event_at),
                          }),
                );
            },
            onError: fail,
            onSettled: (_data, error) => {
                if (error) {
                    awaitingBudgetReadiness.value = false;
                }
            },
        },
    );
};

const pendingTransactionId = ref<number | null>(null);

// Deleting needs no confirmation: the toast offers an undo instead
// (docs/undoable-deletion.md).
/** The undo toast stays at least 30 s; the server window is longer (3 min). */
const UNDO_TOAST_DURATION_MS = 30_000;

const transactionTable =
    useTemplateRef<InstanceType<typeof TransactionTable>>('transactionTable');

const onRemoveTransaction = (transactionId: number) => {
    const tx = transactions.value.find((row) => row.id === transactionId);
    if (tx === undefined || pendingTransactionId.value !== null) {
        return;
    }
    pendingTransactionId.value = tx.id;
    deleteTransaction.mutate(
        { transactionId: tx.id },
        {
            onSuccess: () => {
                // The deleted row's trash button goes away: focus returns to
                // the table, not <body>, unless the user already moved on.
                const active = document.activeElement;
                if (
                    active === null ||
                    active === document.body ||
                    transactionTable.value?.contains(active)
                ) {
                    transactionTable.value?.focus();
                }
                toast.success(t('ledger.toast.transactionDeleted'), {
                    duration: UNDO_TOAST_DURATION_MS,
                    action: {
                        label: t('ledger.toast.undo'),
                        onClick: () =>
                            restoreTransaction.mutate({
                                transactionId: tx.id,
                                ledgerId: tx.ledger_id,
                            }),
                    },
                });
            },
            onSettled: () => {
                pendingTransactionId.value = null;
            },
            onError: fail,
        },
    );
};

const formHeading = useTemplateRef<HTMLElement>('formHeading');
const batchStatus = useTemplateRef<HTMLElement>('batchStatus');
const dateLabel = (date: string) =>
    formatCalendarDate(date, locale.value, { dateStyle: 'medium' });

function selectTransaction(id: number, checked: boolean) {
    if (transactionPending.value || !editableIds.value.has(id)) return;
    if (checked && !selectionFull.value) selectedIds.value.add(id);
    if (!checked) selectedIds.value.delete(id);
}

function clearSelection() {
    selectedIds.value = new Set();
    transactionTable.value?.focus();
}

async function showUpdateMonth() {
    const feedback = batchFeedback.value;
    if (!feedback || !feedbackLedger.value) return;
    selectedLedgerId.value = feedback.ledgerId;
    await nextTick();
    viewMonth.value = feedback.month;
    transactionTable.value?.focus();
}

const onBatchUpdate = async (changes: TransactionChanges) => {
    const active = ledger.value;
    const rows = selectedRows.value;
    if (!active || !rows.length || transactionPending.value) return;

    const origin = { ledgerId: active.id, month: viewMonth.value };
    const transactionIds = rows.map((row) => row.id);
    // Keep only the same metadata already visible on the table, not amounts or notes.
    const labels = new Map(
        rows.map((row) => [
            row.id,
            t('ledger.updateFeedback.row', {
                id: row.id,
                envelope: row.name,
                date: dateLabel(row.event_at),
            }),
        ]),
    );
    selectedIds.value = new Set();
    batchFeedback.value = null;
    // A viewer-only envelope permits an edit without offering an Add form.
    // Restore focus after the new mode is rendered, including that case.
    void nextTick().then(() =>
        (formHeading.value ?? batchStatus.value)?.focus(),
    );

    try {
        const { results } = await batchUpdate.mutateAsync({
            ledgerId: active.id,
            profileId: active.profile_id,
            input: { transaction_ids: transactionIds, ...changes },
        });
        batchFeedback.value = {
            ...origin,
            updated: results.filter((result) => result.status === 'updated')
                .length,
            failures: results.flatMap((result) =>
                result.status === 'failed'
                    ? [
                          {
                              id: result.id,
                              label: labels.get(result.id) ?? String(result.id),
                              code: result.code,
                          },
                      ]
                    : [],
            ),
        };
    } catch (error) {
        batchFeedback.value = {
            ...origin,
            error: errorMessage(error, t('ledger.updateFeedback.unconfirmed')),
        };
    }
};
</script>

<template>
    <Head :title="$t('ledger.title')" />

    <div class="flex h-full flex-1 flex-col gap-6 overflow-x-auto p-4">
        <Heading
            :title="$t('ledger.title')"
            :description="$t('ledger.description')"
        >
            <template #title-after>
                <HelpLink topic="ledgers" />
            </template>
        </Heading>

        <SetupJourneyBar
            v-if="!waitingForData && !ledgersLoadFailed"
            page="ledger"
            :suppress-body="ledgers.length === 0"
        />

        <LedgerLoadingScreen v-if="waitingForData" />

        <QueryErrorState
            v-else-if="ledgersLoadFailed"
            :message="$t('ledger.loadError')"
            :retrying="ledgersQuery.isFetching.value"
            @retry="retryLedgers"
        />

        <!-- No ledgers yet: teach the step that comes first. -->
        <TeachingEmptyState
            v-else-if="ledgers.length === 0 && !isProfileOwner"
            :title="$t('ledger.empty.onlyOwnerTitle')"
            :description="$t('ledger.empty.onlyOwner')"
        >
            <template #illustration>
                <LedgerPeriodIllustration />
            </template>
            <template #actions>
                <Button variant="ghost" as-child>
                    <Link href="/help/ledgers">{{
                        $t('ledger.empty.guide')
                    }}</Link>
                </Button>
            </template>
        </TeachingEmptyState>

        <TeachingEmptyState
            v-else-if="ledgers.length === 0 && onboarding && !setupAllowsLedger"
            :title="$t('ledger.empty.lockedTitle')"
            :description="$t('ledger.empty.lockedDescription')"
        >
            <template #illustration>
                <OnboardingIllustration name="ledgerPeriod" locked />
            </template>
            <template #body>
                <EnvelopeSlotMeter
                    :revenue="onboarding.revenue_envelopes"
                    :expense="onboarding.expense_envelopes"
                />
            </template>
            <template #actions>
                <Button as-child class="gap-2">
                    <Link
                        :href="
                            onboarding.missing_revenue_envelopes > 0
                                ? '/envelopes?new=revenue'
                                : '/envelopes?new=expense'
                        "
                    >
                        {{ $t('ledger.empty.lockedAction') }}
                        <Icon
                            name="arrow-forward"
                            class="size-4 rtl:rotate-180"
                            aria-hidden="true"
                        />
                    </Link>
                </Button>
                <Button variant="ghost" as-child>
                    <Link href="/help/ledgers">{{
                        $t('ledger.empty.guide')
                    }}</Link>
                </Button>
            </template>
        </TeachingEmptyState>

        <TeachingEmptyState
            v-else-if="ledgers.length === 0"
            :title="$t('ledger.empty.title')"
            :description="$t('ledger.empty.description')"
        >
            <template #illustration>
                <LedgerPeriodIllustration />
            </template>
            <template #actions>
                <Button
                    v-if="setupAllowsLedger"
                    class="gap-2"
                    @click="showCreate = true"
                >
                    <Icon name="add" class="size-4" aria-hidden="true" />
                    {{ $t('ledger.actions.createLedger') }}
                </Button>
                <p
                    v-else-if="onboardingQuery.isPending.value"
                    class="text-sm text-muted-foreground"
                    role="status"
                >
                    {{ $t('common.loading') }}
                </p>
                <Button variant="ghost" as-child>
                    <Link href="/help/ledgers">{{
                        $t('ledger.empty.guide')
                    }}</Link>
                </Button>
            </template>
        </TeachingEmptyState>

        <template v-else>
            <LedgerSelector
                :ledgers="ledgers"
                :selected-id="selectedLedgerId"
                :permission="ledgerPermission"
                :loading="ledgersQuery.isLoading.value"
                @update:selected-id="selectedLedgerId = $event"
                @close="onClose"
                @reopen="onReopen"
                @create-next="onCreateNext"
                :can-create="isProfileOwner && setupAllowsLedger"
                @share="showShare = true"
                @remove="showDelete = true"
            />

            <div v-if="ledger" class="flex min-w-0 flex-col gap-4">
                <Card v-if="isClosed" class="border-warning/40">
                    <CardContent
                        class="flex items-center gap-3 px-4 py-3 text-sm"
                    >
                        <Icon
                            name="lock"
                            class="size-5 shrink-0 text-warning"
                            aria-hidden="true"
                        />
                        {{ $t('ledger.closedNotice') }}
                    </CardContent>
                </Card>

                <Card
                    v-else-if="
                        selectedRows.length === 0 &&
                        !envelopesQuery.isPending.value &&
                        pickerEnvelopes.length === 0
                    "
                    class="border-warning/40"
                >
                    <CardContent
                        class="flex items-center gap-3 px-4 py-3 text-sm"
                    >
                        <Icon
                            name="info"
                            class="size-5 shrink-0 text-warning"
                            aria-hidden="true"
                        />
                        <span>
                            {{ $t('ledger.envelopesNotice.required') }}
                            <Link
                                :href="envelopesRoute()"
                                class="font-medium text-primary underline underline-offset-4"
                                >{{
                                    $t('ledger.envelopesNotice.manage')
                                }}</Link
                            >
                        </span>
                    </CardContent>
                </Card>

                <Card
                    v-else-if="
                        selectedRows.length === 0 &&
                        !envelopesQuery.isPending.value &&
                        !canAddTransaction
                    "
                    class="border-warning/40"
                >
                    <CardContent
                        class="flex items-center gap-3 px-4 py-3 text-sm"
                    >
                        <Icon
                            name="info"
                            class="size-5 shrink-0 text-warning"
                            aria-hidden="true"
                        />
                        {{ $t('ledger.permissionNotice') }}
                    </CardContent>
                </Card>

                <Card
                    v-else
                    :class="{ 'border-primary': selectedRows.length > 0 }"
                >
                    <CardHeader>
                        <h2
                            ref="formHeading"
                            tabindex="-1"
                            class="scroll-mt-24 text-base font-semibold focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            {{
                                $t(
                                    selectedRows.length > 0
                                        ? 'ledger.editTransaction.title'
                                        : 'ledger.newTransaction.title',
                                )
                            }}
                        </h2>
                        <CardDescription id="transaction-update-hint">
                            {{
                                $t(
                                    selectedRows.length > 0
                                        ? 'ledger.editTransaction.description'
                                        : 'ledger.newTransaction.description',
                                )
                            }}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <TransactionForm
                            id="add-transaction"
                            ref="transactionForm"
                            class="scroll-mt-24"
                            :ledger-id="ledger.id"
                            :envelopes="pickerEnvelopes"
                            :pending="transactionPending"
                            :currency="currency"
                            :default-date="defaultDate"
                            :min-date="ledger.start_date"
                            :max-date="ledger.end_date"
                            :selected-rows="selectedRows"
                            @add="onAddTransaction"
                            @update="onBatchUpdate"
                        />
                    </CardContent>
                </Card>

                <div
                    ref="batchStatus"
                    role="status"
                    aria-atomic="true"
                    tabindex="-1"
                    class="scroll-mt-24 rounded-lg focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <div
                        v-if="batchUpdate.isPending.value || batchFeedback"
                        class="rounded-lg border bg-card p-4 text-sm wrap-anywhere"
                    >
                        <p v-if="batchUpdate.isPending.value">
                            {{ $t('ledger.updateFeedback.pending') }}
                        </p>
                        <p
                            v-else-if="
                                batchFeedback && 'error' in batchFeedback
                            "
                        >
                            <strong>{{
                                $t('ledger.updateFeedback.requestError')
                            }}</strong>
                            {{ feedbackInView ? batchFeedback.error : '' }}
                        </p>
                        <template v-else-if="batchFeedback">
                            <p class="font-medium">
                                {{
                                    $t(
                                        'ledger.updateFeedback.updated',
                                        batchFeedback.updated,
                                    )
                                }}
                                <template v-if="batchFeedback.failures.length">
                                    {{
                                        $t(
                                            'ledger.updateFeedback.failed',
                                            batchFeedback.failures.length,
                                        )
                                    }}
                                </template>
                            </p>
                            <ul
                                v-if="
                                    feedbackInView &&
                                    batchFeedback.failures.length
                                "
                                class="mt-2 list-disc space-y-1 ps-5"
                            >
                                <li
                                    v-for="failure in batchFeedback.failures"
                                    :key="failure.id"
                                >
                                    {{ failure.label }} —
                                    {{
                                        $t(
                                            `ledger.updateFeedback.${failure.code}`,
                                        )
                                    }}
                                </li>
                            </ul>
                        </template>
                        <p
                            v-if="
                                batchFeedback &&
                                !feedbackInView &&
                                feedbackLedger
                            "
                            class="mt-1 text-muted-foreground"
                        >
                            {{
                                $t('ledger.updateFeedback.origin', {
                                    ledger: feedbackLedger.name,
                                    month: feedbackMonthLabel,
                                })
                            }}
                        </p>
                    </div>
                </div>
                <Button
                    v-if="
                        batchFeedback &&
                        !feedbackInView &&
                        feedbackLedger &&
                        ('error' in batchFeedback ||
                            batchFeedback.failures.length > 0)
                    "
                    type="button"
                    variant="outline"
                    size="sm"
                    class="self-start"
                    @click="showUpdateMonth"
                >
                    {{ $t('ledger.updateFeedback.showOrigin') }}
                </Button>

                <div
                    class="flex flex-wrap items-center justify-between gap-x-4 gap-y-3"
                >
                    <h2 class="text-base font-semibold">
                        {{ $t('ledger.table.label') }}
                    </h2>
                    <TransactionMonthNav
                        :month="viewMonth"
                        :first-month="firstOfMonth(ledger.start_date)"
                        :last-month="firstOfMonth(ledger.end_date)"
                        @navigate="navigateMonth"
                    />
                </div>

                <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                    <p
                        role="status"
                        aria-atomic="true"
                        class="text-sm text-muted-foreground"
                    >
                        <template v-if="selectedRows.length">
                            {{
                                $t(
                                    'ledger.selection.count',
                                    selectedRows.length,
                                )
                            }}
                            <template v-if="selectionFull">{{
                                $t('ledger.selection.limit', {
                                    count: TRANSACTION_BATCH_LIMIT,
                                })
                            }}</template>
                        </template>
                        <template v-else-if="editableIds.size">{{
                            $t('ledger.selection.hint')
                        }}</template>
                    </p>
                    <template v-if="selectedRows.length">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            @click="formHeading?.focus()"
                        >
                            {{ $t('ledger.selection.goToForm') }}
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            @click="clearSelection"
                        >
                            {{ $t('ledger.selection.clear') }}
                        </Button>
                    </template>
                </div>

                <TransactionTable
                    ref="transactionTable"
                    :transactions="transactions"
                    :currency="currency"
                    :current-user-id="meId"
                    :permission="ledgerPermission"
                    :open="!isClosed"
                    :pending-id="pendingTransactionId"
                    :editable-ids="editableIds"
                    :selected-ids="selectedIds"
                    :selection-full="selectionFull"
                    :selection-pending="transactionPending"
                    :loading="transactionsQuery.isPending.value"
                    :error="transactionsQuery.isError.value"
                    :refresh-error="transactionsQuery.data.value !== undefined"
                    :retrying="transactionsQuery.isFetching.value"
                    :empty-hint="firstTransactionHint"
                    @remove="onRemoveTransaction"
                    @select="selectTransaction"
                    @retry="transactionsQuery.refetch()"
                />
            </div>
        </template>

        <CreateLedgerDialog
            :open="showCreate"
            @update:open="onCreateDialogOpenChange"
            :pending="createLedger.isPending.value"
            :initial-start-date="
                creatingNextLedger ? nextLedgerPeriod?.startDate : undefined
            "
            :initial-end-date="
                creatingNextLedger ? nextLedgerPeriod?.endDate : undefined
            "
            :lock-start-date="creatingNextLedger"
            @confirm="onCreate"
        />

        <ShareDrawer
            v-if="ledgerId !== null"
            :open="showShare"
            :title="$t('ledger.share.title')"
            :transfer-resource="$t('ledger.share.resource')"
            :members="shareMembers"
            :loading="sharesQuery.isPending.value"
            :error="sharesQuery.isError.value"
            :retrying="sharesQuery.isFetching.value"
            @retry="sharesQuery.refetch()"
            :current-user-id="meId"
            :can-manage="ledgerPermission === 'owner'"
            @update:open="showShare = $event"
            @set-permission="onSetSharePermission"
            @revoke="onRevokeShare"
            @transfer="onTransferOwnership"
        />

        <Dialog :open="showDelete" @update:open="showDelete = false">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>{{ $t('ledger.delete.title') }}</DialogTitle>
                    <DialogDescription>
                        {{ $t('ledger.delete.description') }}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="ghost" @click="showDelete = false">{{
                        $t('common.actions.cancel')
                    }}</Button>
                    <Button
                        variant="destructive"
                        :disabled="deleteLedger.isPending.value"
                        @click="onDelete"
                        >{{
                            $t('ledger.delete.confirm')
                        }}</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <MilestoneDialog
            v-model:open="budgetReadyDialogOpen"
            icon="event-available"
            :title="$t('onboarding.milestones.budgetReady.title')"
            :description="$t('onboarding.milestones.budgetReady.description')"
            :secondary-label="$t('onboarding.milestones.budgetReady.secondary')"
            :primary-label="$t('onboarding.milestones.budgetReady.primary')"
            primary-href="/budget?create=1"
            :journey="journey"
        />
    </div>
</template>
