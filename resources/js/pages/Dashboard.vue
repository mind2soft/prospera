<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import DashboardGrid from '@/components/dashboard/DashboardGrid.vue';
import OverviewEditor from '@/components/dashboard/OverviewEditor.vue';
import OverviewWidget from '@/components/dashboard/OverviewWidget.vue';
import Heading from '@/components/Heading.vue';
import Icon from '@/components/Icon.vue';
import DashboardJourney from '@/components/onboarding/DashboardJourney.vue';
import QueryErrorState from '@/components/QueryErrorState.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { useCurrentProfile } from '@/composables/useCurrentProfile';
import { useDashboardOverview } from '@/composables/useDashboardOverview';
import { useLocale } from '@/composables/useLocale';
import { ApiError, errorMessage } from '@/lib/api';
import { formatCalendarDate } from '@/lib/calendar';
import {
    type Available,
    type Period,
    periods,
    type Widget,
    type WidgetConfig,
} from '@/lib/dashboardOverview';
import { dashboard as dashboardRoute } from '@/routes';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'dashboard.title', href: dashboardRoute() }],
    },
});

const { t } = useI18n();
const { locale } = useLocale();
const {
    profileId,
    currentProfile,
    isError: profilesError,
    refetch: refetchProfiles,
} = useCurrentProfile();
const {
    userId,
    layoutQuery,
    layout,
    batchQuery,
    batch,
    saving,
    saveError,
    save,
    accessError,
    rejectAccess,
} = useDashboardOverview(
    profileId,
    computed(() => currentProfile.value?.currency_revision),
);
const date = (value: string) =>
    formatCalendarDate(value, locale.value, {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    });
const range = computed(
    () =>
        batch.value &&
        (batch.value.from === batch.value.to
            ? date(batch.value.to)
            : t('dashboard.overview.dateBounds', {
                  from: date(batch.value.from),
                  to: date(batch.value.to),
              })),
);
const announcement = ref('');
const editor = ref<{
    id?: string;
    layoutId: number;
    revision: number;
    restricted: boolean;
    trigger?: HTMLElement;
}>();
const removal = ref<{ id: string; revision: number; layoutId: number }>();
const removalTrigger = ref<HTMLElement>();
const addButton = ref<{ $el: HTMLElement }>();
const failure = computed(() =>
    !saveError.value
        ? undefined
        : saveError.value instanceof ApiError && saveError.value.status === 409
          ? t('dashboard.overview.conflict')
          : errorMessage(saveError.value, t('dashboard.toast.saveFailed')),
);

function resultOf(id: string): Available | undefined {
    const result = batch.value?.widgets[id];
    return result?.status === 'available' ? result : undefined;
}

function restricted(widget: Widget) {
    return (
        'status' in widget ||
        batch.value?.widgets[widget.id]?.status === 'restricted'
    );
}

const cards = computed(() =>
    (layout.value?.widgets ?? []).map((widget) => ({
        id: widget.id,
        column_width: widget.column_width,
        restricted: restricted(widget),
        editable: restricted(widget) || !!resultOf(widget.id),
        title: restricted(widget)
            ? t('dashboard.overview.restricted')
            : !resultOf(widget.id) || 'status' in widget
              ? t('dashboard.overview.widget')
              : (widget.title ??
                t(
                    `dashboard.overview.titles.${widget.type === 'summary' ? widget.view_type : widget.type}`,
                )),
    })),
);
const contentById = computed(() => {
    const content: Record<
        string,
        { widget: WidgetConfig; result: Available } | undefined
    > = {};
    for (const widget of layout.value?.widgets ?? []) {
        const result = resultOf(widget.id);
        if (!('status' in widget) && result)
            content[widget.id] = { widget, result };
    }
    return content;
});
const editWidget = computed(() =>
    layout.value?.widgets.find((widget) => widget.id === editor.value?.id),
);
const editorConfiguration = computed(() => {
    const widget = editWidget.value;
    return widget && restricted(widget)
        ? {
              id: widget.id,
              column_width: widget.column_width,
              status: 'restricted' as const,
          }
        : widget;
});

watch(
    [profileId, userId],
    () => {
        editor.value = undefined;
        removal.value = undefined;
        announcement.value = '';
    },
    { flush: 'sync' },
);
watch(
    accessError,
    (rejected) => {
        if (rejected) {
            editor.value = undefined;
            removal.value = undefined;
        }
    },
    { flush: 'sync' },
);
watch(
    () => layout.value?.layout_id,
    (id, previous) => {
        if (previous !== undefined && id !== previous) {
            editor.value = undefined;
            removal.value = undefined;
            announcement.value = '';
        }
    },
);
watch([editWidget, batch, layout], () => {
    if (
        editor.value?.id &&
        (!editWidget.value ||
            (!editor.value.restricted && restricted(editWidget.value)))
    ) {
        editor.value.trigger?.focus();
        editor.value = undefined;
    }
});

function trigger() {
    return document.activeElement instanceof HTMLElement
        ? document.activeElement
        : undefined;
}

function openEditor(id?: string, focusTarget = trigger()) {
    if (!layout.value) return;
    const widget = layout.value.widgets.find((entry) => entry.id === id);
    if (widget && !restricted(widget) && !resultOf(widget.id)) return;
    saveError.value = undefined;
    editor.value = {
        id,
        layoutId: layout.value.layout_id,
        revision: layout.value.revision,
        restricted: widget ? restricted(widget) : false,
        trigger: focusTarget,
    };
}

async function changePeriod(period: Period) {
    const current = layout.value;
    if (current && period !== current.period)
        await save(
            period,
            current.widgets.map(({ id }) => ({ id })),
        );
}

async function configure(config: WidgetConfig) {
    if (!layout.value || !editor.value) return;
    const current = editor.value;
    const widgets = layout.value.widgets.map(({ id }) => ({
        id,
        ...(id === current.id ? config : {}),
    }));
    const success = await save(
        layout.value.period,
        current.id ? widgets : [...widgets, config],
        current.revision,
        current.layoutId,
    );
    if (success && editor.value === current) editor.value = undefined;
}

async function reorder(ids: string[], from: number, to: number) {
    if (!layout.value || saving.value) return;
    const profile = profileId.value;
    if (
        await save(
            layout.value.period,
            ids.map((id) => ({ id })),
        )
    ) {
        if (profile === profileId.value) {
            announcement.value = t('dashboard.overview.moved', {
                from: from + 1,
                position: to + 1,
                count: ids.length,
            });
        }
    }
}

function askRemove(id: string, focusTarget = trigger()) {
    if (layout.value) {
        saveError.value = undefined;
        removal.value = {
            id,
            layoutId: layout.value.layout_id,
            revision: layout.value.revision,
        };
        removalTrigger.value = focusTarget;
    }
}

async function removeWidget() {
    if (!layout.value || !removal.value) return;
    const current = removal.value;
    if (
        (await save(
            layout.value.period,
            layout.value.widgets
                .filter(({ id }) => id !== current.id)
                .map(({ id }) => ({ id })),
            current.revision,
            current.layoutId,
        )) &&
        removal.value === current
    ) {
        removal.value = undefined;
    }
}

function retryLoad() {
    void (profilesError.value ? refetchProfiles() : layoutQuery.refetch());
}

function restoreRemovalFocus(event: Event) {
    event.preventDefault();
    const target = removalTrigger.value;
    if (target?.isConnected) target.focus();
    else addButton.value?.$el.focus();
    removalTrigger.value = undefined;
}
</script>

<template>
    <Head :title="$t('dashboard.title')" />
    <div class="flex min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                :title="$t('dashboard.title')"
                :description="$t('dashboard.overview.subtitle')"
            />
            <Button
                ref="addButton"
                class="min-h-11"
                :disabled="!layout || saving || layout.widgets.length >= 20"
                @click="openEditor()"
            >
                <Icon name="add" class="size-4" aria-hidden="true" />
                {{ $t('dashboard.add') }}
            </Button>
        </div>

        <DashboardJourney />

        <QueryErrorState
            v-if="profilesError || accessError || layoutQuery.isError.value"
            :message="$t('dashboard.loadError')"
            :retrying="layoutQuery.isFetching.value"
            @retry="retryLoad"
        />
        <p
            v-else-if="!layout"
            role="status"
            class="rounded-xl border bg-card p-5 text-sm text-muted-foreground"
        >
            {{ $t('dashboard.overview.loading') }}
        </p>
        <template v-else>
            <section
                :aria-label="$t('dashboard.overview.period')"
                class="flex min-w-0 flex-wrap items-center justify-between gap-3 rounded-xl border bg-card px-3 py-2.5 sm:px-4"
            >
                <fieldset
                    class="flex flex-wrap items-center gap-0.5 rounded-lg bg-muted p-1"
                    :aria-label="$t('dashboard.overview.period')"
                >
                    <Button
                        v-for="period in periods"
                        :key="period"
                        :variant="
                            layout.period === period ? 'default' : 'ghost'
                        "
                        :aria-pressed="layout.period === period"
                        :aria-label="`${period.toUpperCase()} · ${$t(`dashboard.overview.periods.${period}`)}`"
                        size="sm"
                        class="min-h-10 min-w-10 px-2.5 motion-reduce:transition-none"
                        :aria-disabled="saving || undefined"
                        @click="!saving && changePeriod(period)"
                    >
                        {{ period.toUpperCase() }}
                    </Button>
                </fieldset>
                <p aria-live="polite" class="text-sm text-muted-foreground">
                    {{
                        range ||
                        $t(`dashboard.overview.periods.${layout.period}`)
                    }}<span v-if="saving">
                        · {{ $t('dashboard.overview.saving') }}</span
                    >
                </p>
            </section>
            <p
                v-if="failure && !editor && !removal"
                role="alert"
                class="text-sm text-destructive"
            >
                {{ failure }}
            </p>
            <p class="sr-only" role="status">{{ announcement }}</p>
            <section
                v-if="!layout.widgets.length"
                class="space-y-2 rounded-xl border border-dashed bg-card p-8 text-center"
            >
                <h2 class="font-display text-3xl leading-9">
                    {{ $t('dashboard.empty.title') }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{ $t('dashboard.overview.empty') }}
                </p>
            </section>
            <template v-else>
                <QueryErrorState
                    v-if="batchQuery.isError.value"
                    :message="$t('dashboard.overview.dataError')"
                    :retrying="batchQuery.isFetching.value"
                    @retry="batchQuery.refetch()"
                />
                <p v-else-if="!batch" role="status" class="sr-only">
                    {{ $t('dashboard.overview.loading') }}
                </p>
                <DashboardGrid
                    :widgets="cards"
                    :busy="saving"
                    @reorder="reorder"
                    @settings="openEditor"
                    @remove="askRemove"
                >
                    <template #widget="{ id }">
                        <OverviewWidget
                            v-if="batch && contentById[id]"
                            :widget="contentById[id].widget"
                            :result="contentById[id].result"
                            :batch="batch"
                        />
                        <Skeleton
                            v-else-if="!batchQuery.isError.value"
                            class="mt-3 h-8 w-3/4 motion-reduce:animate-none"
                        />
                    </template>
                </DashboardGrid>
            </template>
        </template>

        <OverviewEditor
            v-if="editor && layout"
            :viewer-id="userId"
            :widget="editorConfiguration"
            :saving="saving"
            :error="failure"
            :return-focus="editor.trigger"
            @close="editor = undefined"
            @save="configure"
            @access-rejected="rejectAccess($event)"
        />
        <Dialog
            :open="!!removal"
            @update:open="!$event && !saving && (removal = undefined)"
        >
            <DialogContent
                class="motion-reduce:animate-none"
                @close-auto-focus="restoreRemovalFocus"
            >
                <DialogHeader>
                    <DialogTitle>{{
                        $t('dashboard.removeConfirm.title')
                    }}</DialogTitle>
                    <DialogDescription>{{
                        $t('dashboard.removeConfirm.description')
                    }}</DialogDescription>
                </DialogHeader>
                <p v-if="failure" role="alert" class="text-sm text-destructive">
                    {{ failure }}
                </p>
                <DialogFooter>
                    <Button
                        variant="outline"
                        :disabled="saving"
                        @click="removal = undefined"
                        >{{
                            $t('dashboard.removeConfirm.cancel')
                        }}</Button
                    >
                    <Button
                        variant="destructive"
                        :disabled="saving"
                        @click="removeWidget"
                        >{{
                            $t('dashboard.removeConfirm.confirm')
                        }}</Button
                    >
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
