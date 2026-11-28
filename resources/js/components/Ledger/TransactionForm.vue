<script setup lang="ts">
import { computed, reactive, shallowRef, watch } from 'vue';
import Icon from '@/components/Icon.vue';
import TransactionNoteInput from '@/components/Ledger/TransactionNoteInput.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { useTransactionNoteSuggestions } from '@/composables/ledgerQueries';
import type {
    AddTransactionInput,
    PickerEnvelope,
    TransactionChanges,
} from '@/lib/ledgerApi';
import {
    isValidTransactionAmount,
    transactionBaseline,
    transactionChanges,
} from '@/lib/transactionDraft';
import type { Transaction } from '@/types';

const props = defineProps<{
    ledgerId: number;
    envelopes: PickerEnvelope[];
    currency: string;
    defaultDate: string;
    minDate: string;
    maxDate: string;
    selectedRows: Transaction[];
    pending: boolean;
}>();

const emit = defineEmits<{
    add: [input: AddTransactionInput];
    update: [changes: TransactionChanges];
}>();

const updating = computed(() => props.selectedRows.length > 0);
const baseline = shallowRef(transactionBaseline([]));
const draft = reactive({
    envelopeId: null as number | null,
    amount: '',
    date: '',
    note: '',
    clearNote: false,
});

// Reset unsaved fields when the selection changes, not when a background
// refresh happens to supply new objects for the same selected IDs.
watch(
    () =>
        `${props.ledgerId}:${props.selectedRows.map((row) => row.id).join(',')}`,
    () => {
        const values = transactionBaseline(props.selectedRows);
        baseline.value = values;
        draft.envelopeId = values.envelopeId;
        draft.amount = values.amount === null ? '' : String(values.amount);
        draft.date = updating.value ? (values.date ?? '') : props.defaultDate;
        draft.note = values.note ?? '';
        draft.clearNote = false;
    },
    { immediate: true },
);

const selectedEnvelope = computed(() =>
    props.envelopes.find((e) => e.envelope_id === draft.envelopeId),
);
// An existing row on a viewer-only envelope is editable, but the envelope
// cannot be chosen as a replacement. Show its current name without offering it.
const currentEnvelopeName = computed(() =>
    !selectedEnvelope.value && updating.value
        ? props.selectedRows.find((row) => row.envelope_id === draft.envelopeId)
              ?.name
        : undefined,
);
const noteSuggestions = useTransactionNoteSuggestions(
    () => props.ledgerId,
    () =>
        props.pending || draft.clearNote
            ? null
            : (selectedEnvelope.value?.envelope_id ?? null),
);

const changes = computed(() => transactionChanges(baseline.value, draft));
const validAmount = computed(() => isValidTransactionAmount(draft.amount));
// A profile-currency conversion can round a stored magnitude to zero. Only
// validate a replacement value; an untouched amount is not part of the PATCH.
const unchangedAmount = computed(
    () =>
        updating.value &&
        baseline.value.amount !== null &&
        draft.amount !== '' &&
        Number(draft.amount) === baseline.value.amount,
);
const invalidAmount = computed(
    () => !!draft.amount && !unchangedAmount.value && !validAmount.value,
);
const validDate = computed(
    () =>
        /^\d{4}-\d{2}-\d{2}$/.test(draft.date) &&
        draft.date >= props.minDate &&
        draft.date <= props.maxDate,
);
const valid = computed(() =>
    updating.value
        ? !invalidAmount.value &&
          (!draft.date || validDate.value) &&
          (changes.value.envelope_id === undefined ||
              selectedEnvelope.value !== undefined) &&
          Object.keys(changes.value).length > 0
        : selectedEnvelope.value !== undefined &&
          validAmount.value &&
          validDate.value,
);

function submit() {
    if (props.pending || !valid.value) return;
    if (updating.value) {
        emit('update', changes.value);
    } else if (selectedEnvelope.value) {
        emit('add', {
            envelope_id: selectedEnvelope.value.envelope_id,
            amount: Number(draft.amount),
            event_at: draft.date,
            note: draft.note.trim() || null,
        });
    }
}

defineExpose({
    resetAfterAdd: () => {
        draft.amount = '';
        draft.note = '';
    },
});
</script>

<template>
    <form class="grid gap-4" @submit.prevent="submit">
        <div
            class="grid items-start gap-4 md:grid-cols-[minmax(0,2fr)_minmax(0,1fr)_minmax(0,1fr)]"
        >
            <div class="grid min-w-0 gap-1.5">
                <Label for="transaction-envelope">{{
                    $t('ledger.form.envelope')
                }}</Label>
                <Select
                    :model-value="selectedEnvelope?.envelope_id ?? ''"
                    :disabled="pending || envelopes.length === 0"
                    @update:model-value="
                        (value) => (draft.envelopeId = Number(value))
                    "
                >
                    <SelectTrigger
                        id="transaction-envelope"
                        class="w-full min-w-0"
                    >
                        <SelectValue
                            :placeholder="
                                currentEnvelopeName ??
                                $t(
                                    updating
                                        ? 'ledger.form.mixed'
                                        : 'ledger.form.envelopePlaceholder',
                                )
                            "
                        />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem
                            v-for="e in envelopes"
                            :key="e.envelope_id"
                            :value="e.envelope_id"
                        >
                            <span class="flex items-center gap-2">
                                <span
                                    class="size-2 shrink-0 rounded-full"
                                    :style="{ backgroundColor: e.color }"
                                />
                                {{ e.name }}
                                <span class="text-xs text-muted-foreground">{{
                                    $t(`ledger.direction.${e.direction}`)
                                }}</span>
                            </span>
                        </SelectItem>
                    </SelectContent>
                </Select>
            </div>

            <div class="grid min-w-0 gap-1.5">
                <Label for="transaction-amount">
                    {{ $t('ledger.form.amount') }}
                    <span class="font-normal text-muted-foreground">{{
                        $t('ledger.form.inCurrency', { currency })
                    }}</span>
                </Label>
                <Input
                    id="transaction-amount"
                    :model-value="draft.amount"
                    type="number"
                    :min="unchangedAmount ? 0 : 0.01"
                    max="999999999.99"
                    step="0.01"
                    :disabled="pending"
                    :placeholder="
                        $t(
                            updating && baseline.amount === null
                                ? 'ledger.form.mixed'
                                : 'ledger.form.amountPlaceholder',
                        )
                    "
                    :aria-invalid="invalidAmount"
                    :aria-describedby="
                        invalidAmount ? 'transaction-amount-error' : undefined
                    "
                    class="font-currency tabular-nums"
                    @update:model-value="
                        (value) => (draft.amount = String(value))
                    "
                />
                <p
                    v-if="invalidAmount"
                    id="transaction-amount-error"
                    class="text-sm text-destructive"
                >
                    {{ $t('ledger.form.amountInvalid') }}
                </p>
            </div>

            <div class="grid min-w-0 gap-1.5">
                <Label for="transaction-date">{{
                    $t('ledger.form.eventDate')
                }}</Label>
                <Input
                    id="transaction-date"
                    :model-value="draft.date"
                    type="date"
                    :min="minDate"
                    :max="maxDate"
                    :disabled="pending"
                    :required="!updating"
                    data-testid="event-date"
                    aria-describedby="transaction-date-hint"
                    :aria-invalid="!!draft.date && !validDate"
                    @update:model-value="
                        (value) => (draft.date = String(value))
                    "
                />
                <p
                    id="transaction-date-hint"
                    class="text-sm"
                    :class="
                        draft.date && !validDate
                            ? 'text-destructive'
                            : 'text-muted-foreground'
                    "
                >
                    {{
                        $t(
                            draft.date && !validDate
                                ? 'ledger.form.dateInvalid'
                                : updating && baseline.date === null
                                  ? 'ledger.form.mixedDate'
                                  : 'ledger.form.eventDateHint',
                        )
                    }}
                </p>
            </div>
        </div>

        <TransactionNoteInput
            id="transaction-note"
            v-model="draft.note"
            :placeholder="
                $t(
                    updating && baseline.note === null
                        ? 'ledger.form.mixed'
                        : 'ledger.form.notePlaceholder',
                )
            "
            :suggestions="noteSuggestions.data.value ?? []"
            :disabled="pending || draft.clearNote"
        />

        <div
            class="flex flex-wrap items-center justify-between gap-3 border-t pt-3"
        >
            <div v-if="updating" class="flex items-center gap-2">
                <Checkbox
                    id="transaction-clear-note"
                    v-model="draft.clearNote"
                    class="size-6"
                    :disabled="pending"
                />
                <Label for="transaction-clear-note">{{
                    $t('ledger.form.clearNotes')
                }}</Label>
            </div>
            <p
                v-else-if="!valid"
                id="transaction-form-hint"
                class="text-sm text-muted-foreground"
            >
                {{ $t('ledger.form.hint') }}
            </p>
            <Button
                type="submit"
                class="ms-auto gap-1.5"
                :disabled="!valid || pending"
                :aria-busy="pending"
                :aria-describedby="
                    !valid
                        ? updating
                            ? 'transaction-update-hint'
                            : 'transaction-form-hint'
                        : undefined
                "
            >
                <Spinner v-if="pending" aria-hidden="true" />
                <Icon
                    v-else
                    :name="updating ? 'check' : 'add'"
                    class="size-4"
                    aria-hidden="true"
                />
                {{ $t(updating ? 'ledger.form.update' : 'ledger.form.add') }}
            </Button>
        </div>
    </form>
</template>
