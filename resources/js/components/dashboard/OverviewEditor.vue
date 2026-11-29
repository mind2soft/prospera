<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useEnvelopeOptions } from '@/composables/envelopeQueries';
import {
    isDashboardAccessRejection,
    views,
    type Widget,
    type WidgetConfig,
    type WidgetType,
} from '@/lib/dashboardOverview';

const props = defineProps<{
    viewerId: number;
    widget?: Widget;
    saving: boolean;
    error?: string;
    returnFocus?: HTMLElement;
}>();
const emit = defineEmits<{
    close: [];
    save: [config: WidgetConfig];
    'access-rejected': [error: unknown];
}>();
const { t } = useI18n();
const original =
    props.widget && !('status' in props.widget) ? props.widget : undefined;
const type = ref<WidgetType | undefined>(original?.type);
const view = ref<WidgetConfig['view_type']>(original?.view_type ?? 'income');
const width = ref(props.widget?.column_width ?? 1);
const title = ref(original?.title ?? '');
const overlay = ref(original?.budget_overlay ?? false);
const individuals = ref(
    original?.selection.flatMap((entry) =>
        entry.kind === 'envelope' ? [entry.envelope_id] : [],
    ) ?? [],
);
let nextGroup = 0;
const groups = ref(
    original?.selection.flatMap((entry) =>
        entry.kind === 'group'
            ? [
                  {
                      key: ++nextGroup,
                      name: entry.name,
                      ids: [...entry.envelope_ids],
                  },
              ]
            : [],
    ) ?? [],
);
const options = useEnvelopeOptions(props.viewerId);
watch(
    () => options.error.value,
    (error) => {
        if (isDashboardAccessRejection(error)) emit('access-rejected', error);
    },
);
const envelopes = computed(() =>
    (options.data.value ?? []).filter(
        (envelope) =>
            envelope.permission !== 'none' &&
            (type.value === 'spending_breakdown' ||
            (type.value === 'summary' && view.value === 'expenses')
                ? envelope.direction === 'expense'
                : type.value === 'summary' && view.value === 'income'
                  ? envelope.direction === 'revenue'
                  : true),
    ),
);
const directions = computed(
    () => new Map(envelopes.value.map((row) => [row.id, row.direction])),
);
const allIds = computed(() => [
    ...individuals.value,
    ...groups.value.flatMap((group) => group.ids),
]);
const formError = computed(() => {
    if (allIds.value.length > 50) return t('dashboard.overview.editor.limit');
    if (
        view.value === 'donut' &&
        individuals.value.length + groups.value.length > 6
    )
        return t('dashboard.overview.editor.donutLimit');
    if (
        new Set(allIds.value).size !== allIds.value.length ||
        allIds.value.some((id) => !directions.value.has(id))
    )
        return t('dashboard.overview.editor.unavailable');
    if (
        groups.value.some(
            (group) =>
                !group.name.trim() ||
                !group.ids.length ||
                new Set(group.ids.map((id) => directions.value.get(id)))
                    .size !== 1,
        )
    )
        return t('dashboard.overview.editor.groupRequired');
    return undefined;
});

const field =
    'block min-h-10 w-full rounded-md border border-input bg-background px-3 text-sm focus-visible:ring-2 focus-visible:ring-ring';
const caption = ref<HTMLElement>();
const prefix = useId();
const types = Object.keys(views) as WidgetType[];

function choose(selected: WidgetType) {
    type.value = selected;
    view.value = views[selected][0];
    width.value =
        props.widget?.column_width ??
        (selected === 'summary'
            ? 1
            : selected === 'spending_breakdown'
              ? 2
              : 3);
    title.value = '';
    overlay.value = false;
    individuals.value = [];
    groups.value = [];
    void nextTick().then(() => caption.value?.focus());
}

function restoreFocus(event: Event) {
    event.preventDefault();
    props.returnFocus?.focus();
}

function cleanSelection() {
    individuals.value = individuals.value.filter((id) =>
        directions.value.has(id),
    );
    groups.value = groups.value.flatMap((group) => {
        const ids = group.ids.filter((id) => directions.value.has(id));
        return ids.length ? [{ ...group, ids }] : [];
    });
}

function toggle(ids: number[], id: number, checked: boolean) {
    if (checked && !allIds.value.includes(id) && allIds.value.length < 50)
        ids.push(id);
    if (!checked) {
        const index = ids.indexOf(id);
        if (index !== -1) ids.splice(index, 1);
    }
}

function submit() {
    if (
        !type.value ||
        formError.value ||
        props.saving ||
        !options.isSuccess.value
    )
        return;
    emit('save', {
        type: type.value,
        view_type: view.value,
        column_width: width.value,
        title: title.value.trim() || null,
        budget_overlay: type.value === 'spending_breakdown' && overlay.value,
        selection: [
            ...individuals.value.map((id) => ({
                kind: 'envelope' as const,
                envelope_id: id,
            })),
            ...groups.value.map((group) => ({
                kind: 'group' as const,
                name: group.name.trim(),
                envelope_ids: [...group.ids],
            })),
        ],
    });
}
</script>

<template>
    <Dialog :open="true" @update:open="!$event && !saving && emit('close')">
        <DialogContent
            class="max-h-[calc(100dvh-2rem)] overflow-auto motion-reduce:animate-none sm:max-w-2xl"
            @close-auto-focus="restoreFocus"
        >
            <DialogHeader>
                <DialogTitle>{{
                    $t(
                        widget
                            ? 'dashboard.overview.editor.edit'
                            : 'dashboard.add',
                    )
                }}</DialogTitle>
                <DialogDescription>{{
                    $t(
                        type
                            ? 'dashboard.overview.editor.configure'
                            : 'dashboard.overview.editor.catalog',
                    )
                }}</DialogDescription>
            </DialogHeader>
            <div v-if="!type" class="grid gap-3 sm:grid-cols-2">
                <button
                    v-for="item in types"
                    :key="item"
                    type="button"
                    class="rounded-xl border bg-card p-4 text-start hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring"
                    @click="choose(item)"
                >
                    <span class="block font-medium">{{
                        $t(`dashboard.overview.catalog.${item}.name`)
                    }}</span>
                    <span class="mt-1 block text-sm text-card-foreground">{{
                        $t(`dashboard.overview.catalog.${item}.description`)
                    }}</span>
                </button>
            </div>
            <form v-else class="space-y-5" @submit.prevent="submit">
                <div
                    class="flex flex-wrap items-center justify-between gap-2 border-b pb-3"
                >
                    <h3 ref="caption" tabindex="-1" class="font-medium">
                        {{ $t(`dashboard.overview.catalog.${type}.name`) }}
                    </h3>
                    <Button
                        v-if="!original"
                        type="button"
                        variant="outline"
                        :disabled="saving"
                        @click="type = undefined"
                        >{{
                            $t('dashboard.overview.editor.back')
                        }}</Button
                    >
                </div>
                <label
                    v-if="type === 'summary'"
                    class="block space-y-1 text-sm font-medium"
                >
                    <span>{{ $t('dashboard.overview.editor.metric') }}</span>
                    <select
                        v-model="view"
                        :class="field"
                        :disabled="saving"
                        @change="cleanSelection"
                    >
                        <option
                            v-for="item in views.summary"
                            :key="item"
                            :value="item"
                        >
                            {{ $t(`dashboard.overview.views.${item}`) }}
                        </option>
                    </select>
                </label>
                <p v-if="options.isPending.value" role="status" class="text-sm">
                    {{ $t('dashboard.overview.loading') }}
                </p>
                <div
                    v-else-if="options.isError.value"
                    role="alert"
                    class="flex flex-wrap items-center gap-3 text-sm"
                >
                    {{ $t('dashboard.overview.editor.envelopeError') }}
                    <Button
                        type="button"
                        variant="outline"
                        @click="options.refetch()"
                        >{{
                            $t('common.actions.retry')
                        }}</Button
                    >
                </div>
                <fieldset v-else :disabled="saving" class="space-y-3">
                    <legend class="font-medium">
                        {{ $t('dashboard.settings.selection') }}
                    </legend>
                    <p class="text-sm text-muted-foreground">
                        {{
                            $t(
                                envelopes.length
                                    ? 'dashboard.overview.editor.selectionHelp'
                                    : 'dashboard.overview.editor.noEnvelopes',
                            )
                        }}
                    </p>
                    <div
                        v-if="envelopes.length"
                        class="grid max-h-44 gap-1 overflow-auto rounded-md border p-2 sm:grid-cols-2"
                    >
                        <label
                            v-for="row in envelopes"
                            :key="row.id"
                            :for="`${prefix}-individual-${row.id}`"
                            class="flex min-h-9 min-w-0 items-center gap-2 text-sm"
                        >
                            <Checkbox
                                :id="`${prefix}-individual-${row.id}`"
                                :model-value="individuals.includes(row.id)"
                                :disabled="
                                    !individuals.includes(row.id) &&
                                    (allIds.includes(row.id) ||
                                        allIds.length >= 50)
                                "
                                @update:model-value="
                                    toggle(individuals, row.id, $event === true)
                                "
                            />
                            <span class="wrap-break-word"
                                >{{ row.name }}
                                <span class="text-xs text-muted-foreground"
                                    >·
                                    {{
                                        $t(
                                            `dashboard.overview.direction.${row.direction}`,
                                        )
                                    }}</span
                                ></span
                            >
                        </label>
                    </div>
                    <fieldset
                        v-for="(group, index) in groups"
                        :key="group.key"
                        class="space-y-3 rounded-lg border p-3"
                    >
                        <legend class="px-1 text-sm font-medium">
                            {{
                                $t('dashboard.overview.editor.groupNumber', {
                                    position: index + 1,
                                })
                            }}
                        </legend>
                        <label
                            class="block space-y-1 text-sm font-medium"
                            :for="`${prefix}-${group.key}`"
                        >
                            <span>{{
                                $t('dashboard.settings.groupName')
                            }}</span>
                            <Input
                                :id="`${prefix}-${group.key}`"
                                v-model="group.name"
                                maxlength="60"
                            />
                        </label>
                        <div
                            class="grid max-h-36 gap-1 overflow-auto sm:grid-cols-2"
                        >
                            <label
                                v-for="row in envelopes"
                                :key="row.id"
                                :for="`${prefix}-group-${group.key}-${row.id}`"
                                class="flex min-h-9 min-w-0 items-center gap-2 text-sm"
                            >
                                <Checkbox
                                    :id="`${prefix}-group-${group.key}-${row.id}`"
                                    :model-value="group.ids.includes(row.id)"
                                    :disabled="
                                        !group.ids.includes(row.id) &&
                                        (allIds.includes(row.id) ||
                                            allIds.length >= 50 ||
                                            (group.ids.length > 0 &&
                                                directions.get(group.ids[0]) !==
                                                    row.direction))
                                    "
                                    @update:model-value="
                                        toggle(
                                            group.ids,
                                            row.id,
                                            $event === true,
                                        )
                                    "
                                />
                                <span class="wrap-break-word"
                                    >{{ row.name }}
                                    <span class="text-xs text-muted-foreground"
                                        >·
                                        {{
                                            $t(
                                                `dashboard.overview.direction.${row.direction}`,
                                            )
                                        }}</span
                                    ></span
                                >
                            </label>
                        </div>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            @click="groups.splice(index, 1)"
                            >{{
                                $t('dashboard.overview.editor.removeGroup')
                            }}</Button
                        >
                    </fieldset>
                    <Button
                        v-if="
                            envelopes.some((row) => !allIds.includes(row.id)) &&
                            groups.length < 50
                        "
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="
                            groups.push({ key: ++nextGroup, name: '', ids: [] })
                        "
                        >{{
                            $t('dashboard.settings.addGroup')
                        }}</Button
                    >
                </fieldset>
                <label
                    v-if="type === 'spending_breakdown'"
                    :for="`${prefix}-overlay`"
                    class="flex items-start gap-2 rounded-lg border bg-muted p-3 text-sm"
                >
                    <Checkbox
                        :id="`${prefix}-overlay`"
                        v-model="overlay"
                        :disabled="saving"
                    />
                    <span
                        ><span class="block font-medium">{{
                            $t('dashboard.overview.editor.overlay')
                        }}</span><span class="text-muted-foreground">{{
                            $t('dashboard.overview.editor.overlayHelp')
                        }}</span></span
                    >
                </label>
                <div class="grid gap-4 sm:grid-cols-2">
                    <label
                        class="block space-y-1 text-sm font-medium sm:col-span-2"
                        :for="`${prefix}-title`"
                    >
                        <span>{{
                            $t('dashboard.overview.editor.optionalTitle')
                        }}</span>
                        <Input
                            :id="`${prefix}-title`"
                            v-model="title"
                            maxlength="60"
                            :placeholder="
                                $t('dashboard.settings.titlePlaceholder')
                            "
                            :disabled="saving"
                        />
                    </label>
                    <label
                        v-if="type !== 'summary'"
                        class="block space-y-1 text-sm font-medium"
                    >
                        <span>{{ $t('dashboard.settings.viewType') }}</span>
                        <select
                            v-model="view"
                            :class="field"
                            :disabled="saving"
                        >
                            <option
                                v-for="item in views[type]"
                                :key="item"
                                :value="item"
                            >
                                {{ $t(`dashboard.overview.views.${item}`) }}
                            </option>
                        </select>
                    </label>
                    <label class="block space-y-1 text-sm font-medium">
                        <span>{{ $t('dashboard.settings.columnWidth') }}</span>
                        <select
                            v-model.number="width"
                            :class="field"
                            :disabled="saving"
                        >
                            <option v-for="item in 5" :key="item" :value="item">
                                {{ item }}
                            </option>
                        </select>
                    </label>
                </div>
                <p
                    v-if="error || (options.isSuccess.value && formError)"
                    role="alert"
                    class="text-sm text-destructive"
                >
                    {{ error || formError }}
                </p>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="saving"
                        @click="emit('close')"
                        >{{
                            $t('dashboard.removeConfirm.cancel')
                        }}</Button
                    >
                    <Button
                        type="submit"
                        :disabled="
                            saving || !!formError || !options.isSuccess.value
                        "
                        >{{
                            $t(
                                saving
                                    ? 'dashboard.overview.saving'
                                    : widget
                                      ? 'dashboard.overview.editor.save'
                                      : 'dashboard.add',
                            )
                        }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
