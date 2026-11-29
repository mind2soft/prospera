<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { useQueryClient } from '@tanstack/vue-query';
import { RadioGroupIndicator, RadioGroupItem, RadioGroupRoot } from 'reka-ui';
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import {
    destroy,
    store,
    update,
} from '@/actions/App/Http/Controllers/EnvelopeController';
import Heading from '@/components/Heading.vue';
import HelpLink from '@/components/HelpLink.vue';
import Icon from '@/components/Icon.vue';
import InputError from '@/components/InputError.vue';
import EnvelopeFlowIllustration from '@/components/onboarding/illustrations/EnvelopeFlowIllustration.vue';
import MilestoneDialog from '@/components/onboarding/MilestoneDialog.vue';
import SetupJourneyBar from '@/components/onboarding/SetupJourneyBar.vue';
import StarterEnvelopeChips from '@/components/onboarding/StarterEnvelopeChips.vue';
import TeachingEmptyState from '@/components/onboarding/TeachingEmptyState.vue';
import ScheduleDrawer from '@/components/schedules/ScheduleDrawer.vue';
import ShareDrawer from '@/components/share/ShareDrawer.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { invalidateDashboardData } from '@/composables/dashboardQueries';
import {
    envelopeKeys,
    useEnvelopeShares,
    useRemoveEnvelopeShare,
    useSetEnvelopeShare,
    useTransferEnvelopeOwnership,
} from '@/composables/envelopeQueries';
import { useOnboardingProgress } from '@/composables/onboardingQueries';
import { useProfileCircle } from '@/composables/profileQueries';
import { useCurrentProfile } from '@/composables/useCurrentProfile';
import { useOnboardingJourney } from '@/composables/useOnboardingJourney';
import { useOnceFlag } from '@/composables/useOnceFlag';
import { errorMessage } from '@/lib/api';
import { stripDeepLink } from '@/lib/focusAnchor';
import { envelopes as envelopesRoute } from '@/routes';
import type { Envelope, ResourcePermission } from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'envelopes.title',
                href: envelopesRoute(),
            },
        ],
    },
});

const { t } = useI18n();

type Props = {
    envelopes?: Envelope[];
};

const props = withDefaults(defineProps<Props>(), {
    envelopes: () => [],
});

const { currentProfile } = useCurrentProfile();
const onboardingQuery = useOnboardingProgress();
const queryClient = useQueryClient();
const refreshEnvelopeOptions = () => {
    void queryClient.invalidateQueries({ queryKey: envelopeKeys.options });
    invalidateDashboardData(queryClient);
};
const onboarding = computed(() => onboardingQuery.data.value);
const { journey } = useOnboardingJourney();
const congratulationsOpen = ref(false);
const shouldCongratulateAfterCreate = ref(false);
const envelopesMilestone = useOnceFlag(() =>
    currentProfile.value
        ? `prospera.onboarding.envelopes-complete.${currentProfile.value.id}`
        : null,
);

watch(
    () =>
        [
            currentProfile.value?.id,
            onboarding.value?.can_create_ledger,
        ] as const,
    ([profileId, ready]) => {
        if (!profileId || !ready || !shouldCongratulateAfterCreate.value)
            return;
        shouldCongratulateAfterCreate.value = false;
        // The dialog is a one-time nudge, not required for setup.
        if (!envelopesMilestone.seen.value) {
            envelopesMilestone.markSeen();
            congratulationsOpen.value = true;
        }
    },
    { immediate: true },
);

const meId = computed(() => usePage().props.auth.user.id);

const palette = [
    { name: 'envelopes.colors.indigo', value: '#6366f1' },
    { name: 'envelopes.colors.blue', value: '#3b82f6' },
    { name: 'envelopes.colors.sky', value: '#0ea5e9' },
    { name: 'envelopes.colors.teal', value: '#14b8a6' },
    { name: 'envelopes.colors.emerald', value: '#10b981' },
    { name: 'envelopes.colors.amber', value: '#f59e0b' },
    { name: 'envelopes.colors.orange', value: '#f97316' },
    { name: 'envelopes.colors.rose', value: '#f43f5e' },
    { name: 'envelopes.colors.violet', value: '#8b5cf6' },
    { name: 'envelopes.colors.slate', value: '#64748b' },
];

const typeOptions = [
    { value: 'expense', label: 'envelopes.form.expense', icon: 'south-west' },
    { value: 'revenue', label: 'envelopes.form.revenue', icon: 'north-east' },
] as const;

const defaults = {
    name: '',
    type: 'expense' as 'expense' | 'revenue',
    color: '#6366f1',
};

const form = useForm(defaults);

const dialogOpen = ref(false);
const deleteDialogOpen = ref(false);
const toDelete = ref<Envelope | null>(null);
const editing = ref<Envelope | null>(null);
const shareTargetId = ref<number | null>(null);
const scheduleTargetId = ref<number | null>(null);

const expenseEnvelopes = computed(() =>
    props.envelopes.filter((c) => c.direction === 'expense'),
);
const revenueEnvelopes = computed(() =>
    props.envelopes.filter((c) => c.direction === 'revenue'),
);

/** New envelopes cycle through the palette, so each starts distinct. */
const nextColor = (): string =>
    palette[props.envelopes.length % palette.length].value;

const openCreate = (
    prefill: { name?: string; direction?: 'expense' | 'revenue' } = {},
) => {
    editing.value = null;
    form.defaults({ ...defaults, color: nextColor() });
    form.reset();
    form.name = prefill.name ?? '';
    form.type = prefill.direction ?? defaults.type;
    dialogOpen.value = true;
};

const ownedNames = computed(() =>
    props.envelopes
        .filter((envelope) => envelope.permission === 'owner')
        .map((envelope) => envelope.name),
);

// Deep link (docs/onboarding.md): /envelopes?new=revenue|expense[&name=…]
// opens the create dialog prefilled, once.
onMounted(() => {
    const query = new URLSearchParams(usePage().url.split('?')[1] ?? '');
    const direction = query.get('new');
    if (direction !== 'revenue' && direction !== 'expense') {
        return;
    }
    openCreate({ direction, name: query.get('name')?.slice(0, 255) });
    stripDeepLink();
});

const openEdit = (envelope: Envelope) => {
    editing.value = envelope;
    form.defaults({ ...defaults });
    form.reset();
    form.name = envelope.name;
    form.type = envelope.direction;
    form.color = envelope.color;
    dialogOpen.value = true;
};

/**
 * Validation failures come back as Inertia errors — surface them as a toast
 * alongside the inline field errors so destructive/mutation actions never
 * fail silently.
 */
const failForm = () => {
    const first = Object.values(form.errors)[0];
    if (first) {
        toast.error(first);
    }
};

const firstPageError = (): string | undefined => {
    const errors = usePage().props.errors as
        | Record<string, string | string[]>
        | undefined;
    const first = Object.values(errors ?? {})[0];
    return Array.isArray(first) ? first[0] : first;
};

const save = () => {
    if (editing.value) {
        form.put(update.url(editing.value.id), {
            preserveScroll: true,
            onSuccess: () => {
                dialogOpen.value = false;
                refreshEnvelopeOptions();
            },
            onError: failForm,
        });
    } else {
        shouldCongratulateAfterCreate.value =
            onboarding.value?.can_create_ledger === false;
        form.post(store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                dialogOpen.value = false;
                refreshEnvelopeOptions();
                form.reset();
                void queryClient.invalidateQueries({
                    queryKey: ['onboarding', 'progress'],
                });
            },
            onError: () => {
                shouldCongratulateAfterCreate.value = false;
                failForm();
            },
        });
    }
};

const confirmDelete = (envelope: Envelope) => {
    toDelete.value = envelope;
    deleteDialogOpen.value = true;
};

const remove = () => {
    if (!toDelete.value) {
        return;
    }
    router.delete(destroy.url(toDelete.value.id), {
        preserveScroll: true,
        onSuccess: () => {
            deleteDialogOpen.value = false;
            toDelete.value = null;
            refreshEnvelopeOptions();
            void queryClient.invalidateQueries({
                queryKey: ['onboarding', 'progress'],
            });
        },
        onError: () => {
            toast.error(firstPageError() ?? t('envelopes.delete.failed'));
        },
    });
};

const shareTarget = computed(
    () => props.envelopes.find((c) => c.id === shareTargetId.value) ?? null,
);

// Schedules are managed by the envelope owner only (the API agrees).
const scheduleTarget = computed(
    () =>
        props.envelopes.find(
            (c) => c.id === scheduleTargetId.value && c.permission === 'owner',
        ) ?? null,
);

// --- share drawer (mutations live here — the drawer is presentational) -----
const sharesQuery = useEnvelopeShares(computed(() => shareTargetId.value));
const circleQuery = useProfileCircle(
    computed(() => shareTargetId.value !== null),
);

const setShare = useSetEnvelopeShare();
const removeShare = useRemoveEnvelopeShare();
const transferOwnership = useTransferEnvelopeOwnership();

const shareMembers = computed(() => sharesQuery.data.value ?? []);

const shareFail = (e: unknown) => {
    toast.error(errorMessage(e, t('share.toast.failed')));
};

const onSetSharePermission = (
    userId: number,
    permission: ResourcePermission,
) => {
    const id = shareTargetId.value;
    if (id === null) {
        return;
    }
    setShare.mutate(
        { envelopeId: id, userId, permission },
        {
            onSuccess: () => toast.success(t('share.toast.accessUpdated')),
            onError: shareFail,
        },
    );
};

const onGrantShare = (userId: number, permission: ResourcePermission) => {
    const id = shareTargetId.value;
    if (id === null) {
        return;
    }
    setShare.mutate(
        { envelopeId: id, userId, permission },
        {
            onSuccess: () => toast.success(t('share.toast.accessGranted')),
            onError: shareFail,
        },
    );
};

const onRevokeShare = (userId: number) => {
    const id = shareTargetId.value;
    if (id === null) {
        return;
    }
    removeShare.mutate(
        { envelopeId: id, userId },
        {
            onSuccess: () => toast.success(t('share.toast.accessRevoked')),
            onError: shareFail,
        },
    );
};

const onTransferOwnership = (userId: number) => {
    const id = shareTargetId.value;
    if (id === null) {
        return;
    }
    transferOwnership.mutate(
        { envelopeId: id, userId },
        {
            onSuccess: () => {
                // Envelope ownership changed — the Inertia props (and with
                // them `canManage`) are stale until reload; close the drawer.
                shareTargetId.value = null;
                toast.success(t('share.toast.ownershipTransferred'));
            },
            onError: shareFail,
        },
    );
};

const roleLabel: Record<string, string> = {
    owner: 'envelopes.role.owner',
    contributor: 'envelopes.role.contributor',
    viewer: 'envelopes.role.viewer',
    none: 'envelopes.role.none',
};
</script>

<template>
    <Head :title="$t('envelopes.title')" />

    <div class="flex h-full flex-1 flex-col gap-6 overflow-x-auto p-4">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <Heading
                :title="$t('envelopes.title')"
                :description="$t('envelopes.description')"
            >
                <template #title-after>
                    <HelpLink topic="envelopes" />
                </template>
            </Heading>
            <Button
                v-if="props.envelopes.length"
                class="gap-2"
                @click="openCreate()"
            >
                <Icon name="add" class="size-5" aria-hidden="true" />
                {{ $t('envelopes.newEnvelope') }}
            </Button>
        </div>

        <SetupJourneyBar
            page="envelopes"
            :suppress-body="!props.envelopes.length"
            :existing-names="ownedNames"
            @pick="openCreate($event)"
        >
            <template #action>
                <Button variant="outline" class="gap-2" @click="openCreate()">
                    <Icon name="add" class="size-4" aria-hidden="true" />
                    {{ $t('onboarding.journey.addEnvelope') }}
                </Button>
            </template>
        </SetupJourneyBar>

        <!-- Empty state: teaches the first step. -->
        <TeachingEmptyState
            v-if="!props.envelopes.length"
            :title="$t('envelopes.empty.title')"
            :description="$t('envelopes.empty.description')"
        >
            <template #illustration>
                <EnvelopeFlowIllustration />
            </template>
            <template #body>
                <StarterEnvelopeChips mode="emit" @pick="openCreate($event)" />
            </template>
            <template #actions>
                <Button class="gap-2" @click="openCreate()">
                    <Icon name="add" class="size-4" aria-hidden="true" />
                    {{ $t('envelopes.empty.create') }}
                </Button>
                <Button variant="ghost" as-child>
                    <Link href="/help/envelopes">{{
                        $t('envelopes.empty.guide')
                    }}</Link>
                </Button>
            </template>
            <template #tip>
                {{ $t('onboarding.starter.savingsNote') }}
            </template>
        </TeachingEmptyState>

        <!-- Envelope groups -->
        <div v-else class="space-y-8">
            <section
                v-for="group in [
                    {
                        type: 'expense',
                        title: 'envelopes.groups.expenses',
                        empty: 'envelopes.groups.expensesEmpty',
                    },
                    {
                        type: 'revenue',
                        title: 'envelopes.groups.revenue',
                        empty: 'envelopes.groups.revenueEmpty',
                    },
                ]"
                :key="group.type"
                class="space-y-4"
                :aria-labelledby="`envelope-group-${group.type}`"
            >
                <div class="flex items-center gap-3">
                    <h2
                        :id="`envelope-group-${group.type}`"
                        class="text-sm font-medium text-muted-foreground"
                    >
                        {{ $t(group.title) }}
                    </h2>
                    <div
                        class="h-px flex-1 bg-linear-to-r from-border to-transparent"
                    />
                </div>

                <div
                    v-if="
                        group.type === 'expense'
                            ? expenseEnvelopes.length
                            : revenueEnvelopes.length
                    "
                    class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3"
                >
                    <Card
                        v-for="envelope in group.type === 'expense'
                            ? expenseEnvelopes
                            : revenueEnvelopes"
                        :key="envelope.id"
                        class="group border-sidebar-border/70 py-0 transition-all hover:border-primary/30 hover:shadow-md dark:border-sidebar-border"
                    >
                        <CardContent class="flex items-center gap-3 p-4">
                            <div
                                class="flex size-10 shrink-0 items-center justify-center rounded-xl border-2 text-lg font-semibold text-foreground"
                                :style="{
                                    backgroundColor: `${envelope.color}1a`,
                                    borderColor: envelope.color,
                                }"
                                aria-hidden="true"
                            >
                                {{ envelope.name.charAt(0).toUpperCase() }}
                            </div>

                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium">
                                    {{ envelope.name }}
                                </p>
                            </div>

                            <Badge
                                v-if="envelope.permission !== 'owner'"
                                variant="secondary"
                                class="shrink-0"
                            >
                                {{ $t(roleLabel[envelope.permission]) }}
                            </Badge>

                            <DropdownMenu
                                v-if="envelope.permission === 'owner'"
                            >
                                <DropdownMenuTrigger as-child>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        class="size-8 text-muted-foreground opacity-0 transition-opacity group-focus-within:opacity-100 group-hover:opacity-100 focus-visible:opacity-100 data-[state=open]:opacity-100 pointer-coarse:opacity-100"
                                        :aria-label="
                                            $t('envelopes.optionsFor', {
                                                name: envelope.name,
                                            })
                                        "
                                    >
                                        <Icon
                                            name="more-vert"
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    <DropdownMenuItem
                                        class="gap-2"
                                        @select="openEdit(envelope)"
                                    >
                                        <Icon
                                            name="edit"
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        {{ $t('common.actions.edit') }}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        class="gap-2"
                                        @select="shareTargetId = envelope.id"
                                    >
                                        <Icon
                                            name="group"
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        {{ $t('envelopes.menu.share') }}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        class="gap-2"
                                        @select="scheduleTargetId = envelope.id"
                                    >
                                        <Icon
                                            name="event-repeat"
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        {{ $t('envelopes.menu.schedules') }}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        variant="destructive"
                                        class="gap-2"
                                        @select="confirmDelete(envelope)"
                                    >
                                        <Icon
                                            name="delete"
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                        {{ $t('envelopes.menu.delete') }}
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </CardContent>
                    </Card>
                </div>

                <p
                    v-else
                    class="rounded-xl border border-dashed border-border px-4 py-6 text-center text-sm text-muted-foreground"
                >
                    {{ $t(group.empty) }}
                </p>
            </section>
        </div>

        <!-- Share drawer -->
        <ShareDrawer
            v-if="shareTarget !== null"
            :open="shareTargetId !== null"
            :title="$t('share.envelope.title')"
            :description="$t('share.envelope.description')"
            :transfer-resource="$t('share.envelope.resource')"
            :members="shareMembers"
            :loading="sharesQuery.isPending.value"
            :error="sharesQuery.isError.value"
            :retrying="sharesQuery.isFetching.value"
            @retry="sharesQuery.refetch()"
            :current-user-id="meId"
            :can-manage="shareTarget.permission === 'owner'"
            :profile-circle="circleQuery.data.value ?? []"
            @update:open="shareTargetId = null"
            @set-permission="onSetSharePermission"
            @grant="onGrantShare"
            @revoke="onRevokeShare"
            @transfer="onTransferOwnership"
        />

        <!-- Schedules drawer (owner only) -->
        <ScheduleDrawer
            :envelope="scheduleTarget"
            @close="scheduleTargetId = null"
        />

        <!-- Create / Edit dialog -->
        <Dialog v-model:open="dialogOpen">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {{
                            editing
                                ? $t('envelopes.dialog.editTitle')
                                : $t('envelopes.dialog.newTitle')
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            editing
                                ? $t('envelopes.dialog.editDescription')
                                : $t('envelopes.dialog.newDescription')
                        }}
                    </DialogDescription>
                </DialogHeader>

                <form class="space-y-5" @submit.prevent="save">
                    <div class="grid gap-2">
                        <Label for="envelope-name">{{
                            $t('common.fields.name')
                        }}</Label>
                        <Input
                            id="envelope-name"
                            v-model="form.name"
                            type="text"
                            :placeholder="$t('envelopes.form.namePlaceholder')"
                            autocomplete="off"
                        />
                        <InputError
                            for="envelope-name"
                            :message="form.errors.name"
                        />
                    </div>

                    <div class="grid gap-2">
                        <Label id="envelope-type-label" as="span">{{
                            $t('envelopes.form.type')
                        }}</Label>
                        <RadioGroupRoot
                            id="envelope-type"
                            v-model="form.type"
                            aria-labelledby="envelope-type-label"
                            orientation="horizontal"
                            class="grid grid-cols-2 gap-1 rounded-xl border border-border bg-muted/40 p-1"
                        >
                            <RadioGroupItem
                                v-for="option in typeOptions"
                                :key="option.value"
                                :value="option.value"
                                class="flex items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm font-medium text-muted-foreground transition-colors outline-none hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring data-[state=checked]:bg-background data-[state=checked]:text-foreground data-[state=checked]:shadow-sm data-[state=checked]:ring-1 data-[state=checked]:ring-border"
                            >
                                <Icon
                                    :name="option.icon"
                                    class="size-4"
                                    aria-hidden="true"
                                />
                                {{ $t(option.label) }}
                            </RadioGroupItem>
                        </RadioGroupRoot>
                        <InputError
                            for="envelope-type"
                            :message="form.errors.type"
                        />
                    </div>

                    <div class="grid gap-2">
                        <Label id="envelope-color-label" as="span">{{
                            $t('envelopes.form.color')
                        }}</Label>
                        <RadioGroupRoot
                            id="envelope-color"
                            v-model="form.color"
                            aria-labelledby="envelope-color-label"
                            orientation="horizontal"
                            class="flex flex-wrap gap-2"
                        >
                            <RadioGroupItem
                                v-for="color in palette"
                                :key="color.value"
                                :value="color.value"
                                class="grid size-8 place-items-center rounded-full ring-1 ring-border outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background data-[state=checked]:ring-2 data-[state=checked]:ring-ring data-[state=checked]:ring-offset-2 data-[state=checked]:ring-offset-background"
                                :style="{ backgroundColor: color.value }"
                                :title="$t(color.name)"
                                :aria-label="$t(color.name)"
                            >
                                <RadioGroupIndicator>
                                    <Icon
                                        name="check"
                                        class="size-4 text-white drop-shadow"
                                        aria-hidden="true"
                                    />
                                </RadioGroupIndicator>
                            </RadioGroupItem>
                        </RadioGroupRoot>
                        <InputError
                            for="envelope-color"
                            :message="form.errors.color"
                        />
                    </div>

                    <DialogFooter class="gap-2 pt-2">
                        <Button
                            type="button"
                            variant="ghost"
                            @click="dialogOpen = false"
                        >
                            {{ $t('common.actions.cancel') }}
                        </Button>
                        <Button type="submit" :disabled="form.processing">
                            {{
                                form.processing
                                    ? $t('envelopes.form.saving')
                                    : editing
                                      ? $t('envelopes.form.saveChanges')
                                      : $t('envelopes.form.create')
                            }}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>

        <!-- Delete confirmation dialog -->
        <Dialog v-model:open="deleteDialogOpen">
            <DialogContent class="sm:max-w-sm">
                <DialogHeader>
                    <DialogTitle>{{
                        $t('envelopes.delete.title')
                    }}</DialogTitle>
                    <DialogDescription>
                        <template v-if="toDelete">
                            {{
                                $t('envelopes.delete.description', {
                                    name: toDelete.name,
                                })
                            }}
                        </template>
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter class="gap-2">
                    <Button variant="ghost" @click="deleteDialogOpen = false">
                        {{ $t('common.actions.cancel') }}
                    </Button>
                    <Button variant="destructive" @click="remove">
                        {{ $t('envelopes.delete.confirm') }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <MilestoneDialog
            v-model:open="congratulationsOpen"
            icon="mail"
            :title="$t('onboarding.milestones.envelopesReady.title')"
            :description="
                $t(
                    'onboarding.milestones.envelopesReady.description',
                    { n: ownedNames.length },
                    ownedNames.length,
                )
            "
            :secondary-label="
                $t('onboarding.milestones.envelopesReady.secondary')
            "
            :primary-label="$t('onboarding.milestones.envelopesReady.primary')"
            primary-href="/ledger?create=1"
            :journey="journey"
        />
    </div>
</template>
