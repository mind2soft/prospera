<script setup lang="ts">
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';

const props = defineProps<{
    open: boolean;
    /** The create request is in flight: the parent closes on success. */
    pending?: boolean;
}>();

const emit = defineEmits<{
    (e: 'update:open', value: boolean): void;
    (e: 'confirm'): void;
}>();

const confirm = () => {
    if (props.pending) {
        return;
    }
    emit('confirm');
};
</script>

<template>
    <Dialog :open="open" @update:open="(value) => emit('update:open', value)">
        <DialogContent class="sm:max-w-sm">
            <DialogHeader>
                <DialogTitle>{{ $t('budget.create.title') }}</DialogTitle>
                <DialogDescription>
                    {{ $t('budget.create.description') }}
                </DialogDescription>
            </DialogHeader>

            <DialogFooter>
                <Button variant="ghost" @click="emit('update:open', false)">{{
                    $t('common.actions.cancel')
                }}</Button>
                <Button :disabled="pending" @click="confirm">
                    <Spinner v-if="pending" />
                    {{ $t('budget.create.createDraft') }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
