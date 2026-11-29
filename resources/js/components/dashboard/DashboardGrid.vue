<script setup lang="ts">
import { useElementSize } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import Icon from '@/components/Icon.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { moveItem } from '@/lib/list';

type Card = {
    id: string;
    column_width: number;
    title: string;
    restricted: boolean;
    editable?: boolean;
};
const props = defineProps<{ widgets: Card[]; busy: boolean }>();
const emit = defineEmits<{
    reorder: [ids: string[], from: number, to: number];
    settings: [id: string, trigger?: HTMLElement];
    remove: [id: string, trigger?: HTMLElement];
}>();
const container = ref<HTMLElement>();
const { width } = useElementSize(container);
const columns = computed(() =>
    width.value >= 1100
        ? 5
        : width.value >= 1024
          ? 4
          : width.value >= 768
            ? 3
            : width.value >= 640
              ? 2
              : 1,
);
// Use subtracks so a row of compact tiles can share a partial row evenly
// (e.g. three starter metrics at wide widths). Keep normal width choices
// for mixed rows and never visually reorder widgets to fill holes.
const trackCount = 60;
const spans = computed(() => {
    const result = new Map<string, number>();
    const capacity = columns.value;
    let row: Card[] = [];
    let used = 0;
    const flush = () => {
        const even =
            row.length > 1 && row.every((card) => card.column_width === 1);
        for (const card of row) {
            result.set(
                card.id,
                even
                    ? trackCount / row.length
                    : (Math.min(card.column_width, capacity) * trackCount) /
                          capacity,
            );
        }
        row = [];
        used = 0;
    };
    for (const card of props.widgets) {
        const width = Math.min(card.column_width, capacity);
        if (used + width > capacity) flush();
        row.push(card);
        used += width;
    }
    flush();
    return result;
});
const dragging = ref<string>();
const target = ref<string>();
let handingFocusToDialog = false;

function menuAction(action: 'settings' | 'remove', id: string) {
    const trigger =
        container.value?.querySelector<HTMLElement>(
            `[data-widget-id="${CSS.escape(id)}"] [data-widget-actions]`,
        ) ?? undefined;
    handingFocusToDialog = true;
    if (action === 'settings') emit('settings', id, trigger);
    else emit('remove', id, trigger);
}

function exitMenu(event: Event) {
    if (!handingFocusToDialog) return;
    event.preventDefault();
    handingFocusToDialog = false;
}

function move(from: number, to: number) {
    if (
        props.busy ||
        from === to ||
        Math.min(from, to) < 0 ||
        Math.max(from, to) >= props.widgets.length
    )
        return;
    emit(
        'reorder',
        moveItem(
            props.widgets.map(({ id }) => id),
            from,
            to,
        ),
        from,
        to,
    );
}

function keyMove(event: KeyboardEvent, index: number) {
    const rtl =
        event.currentTarget instanceof HTMLElement &&
        getComputedStyle(event.currentTarget).direction === 'rtl';
    const next: Record<string, number> = {
        ArrowUp: index - 1,
        ArrowDown: index + 1,
        ArrowLeft: index + (rtl ? 1 : -1),
        ArrowRight: index + (rtl ? -1 : 1),
        Home: 0,
        End: props.widgets.length - 1,
    };
    if (!Object.hasOwn(next, event.key)) return;
    event.preventDefault();
    move(index, next[event.key]);
}

function startDrag(event: DragEvent, id: string) {
    if (props.busy || !event.dataTransfer) {
        event.preventDefault();
        return;
    }
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', id);
    dragging.value = id;
}

function clearDrag() {
    dragging.value = undefined;
    target.value = undefined;
}
function dragOver(event: DragEvent, id: string) {
    if (!dragging.value || dragging.value === id || props.busy) return;
    event.preventDefault();
    if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
    target.value = id;
}

function drop(event: DragEvent, index: number) {
    if (!dragging.value) return;
    event.preventDefault();
    move(
        props.widgets.findIndex(({ id }) => id === dragging.value),
        index,
    );
    clearDrag();
}

// Restore focus when a keyed DOM move causes a focused handle to blur.
watch(
    () => props.widgets.map(({ id }) => id).join(','),
    (_, __, onCleanup) => {
        const handle = document.activeElement;
        if (
            !(handle instanceof HTMLElement) ||
            !handle.hasAttribute('data-reorder-handle') ||
            !container.value?.contains(handle)
        )
            return;
        const frame = requestAnimationFrame(() => {
            if (document.activeElement === document.body && handle.isConnected)
                handle.focus();
        });
        onCleanup(() => cancelAnimationFrame(frame));
    },
    { flush: 'pre' },
);
</script>

<template>
    <div ref="container" class="min-w-0">
        <TransitionGroup
            tag="ul"
            name="overview-card"
            class="-mx-2 grid list-none gap-y-4"
            :style="{
                gridTemplateColumns: `repeat(${trackCount}, minmax(0, 1fr))`,
            }"
        >
            <li
                v-for="(card, index) in widgets"
                :key="card.id"
                :style="{
                    gridColumn: `span ${spans.get(card.id)}`,
                }"
                data-widget-card
                :data-widget-id="card.id"
                class="mx-2 min-w-0 rounded-xl"
                :class="{
                    'ring-2 ring-ring': target === card.id,
                    'opacity-60': dragging === card.id,
                }"
                @dragover="dragOver($event, card.id)"
                @drop="drop($event, index)"
            >
                <article
                    class="h-full min-w-0 rounded-xl border bg-card p-3 text-card-foreground sm:p-4"
                    :aria-label="card.title"
                >
                    <header class="flex min-w-0 items-center gap-1">
                        <button
                            type="button"
                            class="-ms-1.5 grid size-9 shrink-0 cursor-grab touch-none place-items-center rounded-md text-muted-foreground hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring"
                            draggable="true"
                            :aria-label="
                                $t('dashboard.widget.reorder', {
                                    title: card.title,
                                })
                            "
                            :title="$t('dashboard.widget.reorderHint')"
                            :aria-disabled="busy || undefined"
                            data-reorder-handle
                            @keydown="keyMove($event, index)"
                            @dragstart="startDrag($event, card.id)"
                            @dragend="clearDrag"
                        >
                            <Icon
                                name="drag-indicator"
                                class="size-4"
                                aria-hidden="true"
                            />
                        </button>
                        <h2
                            class="flex min-w-0 flex-1 items-center gap-2 text-base font-medium wrap-break-word"
                        >
                            <Icon
                                v-if="card.restricted"
                                name="lock"
                                class="size-4 shrink-0"
                                aria-hidden="true"
                            />
                            <span class="min-w-0 wrap-anywhere">{{
                                card.title
                            }}</span>
                        </h2>
                        <DropdownMenu>
                            <DropdownMenuTrigger as-child>
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    class="size-9 shrink-0 text-muted-foreground"
                                    :aria-label="
                                        $t('dashboard.widget.settings')
                                    "
                                    :aria-disabled="busy || undefined"
                                    data-widget-actions
                                    @click="busy && $event.preventDefault()"
                                >
                                    <Icon
                                        name="settings"
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align="end"
                                @close-auto-focus="exitMenu"
                            >
                                <DropdownMenuItem
                                    :disabled="busy || card.editable === false"
                                    @select="menuAction('settings', card.id)"
                                    >{{
                                        $t('dashboard.overview.editor.edit')
                                    }}</DropdownMenuItem
                                >
                                <DropdownMenuItem
                                    :disabled="busy || index === 0"
                                    @select="move(index, index - 1)"
                                    >{{
                                        $t('dashboard.settings.moveEarlier')
                                    }}</DropdownMenuItem
                                >
                                <DropdownMenuItem
                                    :disabled="
                                        busy || index === widgets.length - 1
                                    "
                                    @select="move(index, index + 1)"
                                    >{{
                                        $t('dashboard.settings.moveLater')
                                    }}</DropdownMenuItem
                                >
                                <DropdownMenuSeparator />
                                <DropdownMenuItem
                                    :disabled="busy"
                                    @select="menuAction('remove', card.id)"
                                    >{{
                                        $t('dashboard.widget.remove')
                                    }}</DropdownMenuItem
                                >
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </header>
                    <slot v-if="!card.restricted" name="widget" :id="card.id" />
                </article>
            </li>
        </TransitionGroup>
    </div>
</template>

<style scoped>
@media (prefers-reduced-motion: no-preference) {
    .overview-card-move {
        transition: transform 180ms ease;
    }
    .overview-card-enter-active,
    .overview-card-leave-active {
        transition: opacity 150ms ease;
    }
    .overview-card-enter-from,
    .overview-card-leave-to {
        opacity: 0;
    }
}
</style>
