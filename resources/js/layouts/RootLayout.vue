<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { useQueryClient } from '@tanstack/vue-query';
import { onMounted, onScopeDispose, watch } from 'vue';
import { Toaster } from '@/components/ui/sonner';
import { purgeOverviewCache } from '@/lib/dashboardOverviewCache';

const page = usePage();
const client = useQueryClient();
let channel: BroadcastChannel | undefined;

onMounted(() => {
    try {
        channel = new BroadcastChannel('prospera-auth');
        channel.onmessage = ({ data }) => {
            if (
                data?.type === 'logout' &&
                data.userId === page.props.auth?.user?.id
            ) {
                void client.cancelQueries({ queryKey: ['dashboard'] });
                void purgeOverviewCache(data.userId);
                // A different tab ended this session. Get a new app shell
                // rather than leaving that tab's financial view on screen.
                window.location.reload();
            }
        };
    } catch {
        // Cross-tab notification is optional. The fresh layout remains the
        // authorization gate on every dashboard mount.
    }
});
onScopeDispose(() => channel?.close());

watch(
    () => page.props.auth?.user?.id,
    (current, previous) => {
        if (previous === undefined || previous === current) return;
        void client.cancelQueries({ queryKey: ['dashboard', previous] });
        client.removeQueries({ queryKey: ['dashboard', previous] });
        void purgeOverviewCache(previous).then(() =>
            channel?.postMessage({ type: 'logout', userId: previous }),
        );
    },
    { flush: 'sync' },
);
</script>

<template>
    <slot />
    <!-- Persistent across every page and layout: a toast raised right before
         a visit (or flashed onto an auth page) is never dropped. -->
    <Toaster :container-aria-label="$t('layout.notifications')" />
</template>
