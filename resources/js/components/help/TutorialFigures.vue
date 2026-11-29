<script setup lang="ts">
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import artifacts from '@/lib/help-artifacts.json';
import type { GuideTopic } from '@/lib/helpGuides';

const props = defineProps<{
    topic: GuideTopic;
    section: 'before' | 'steps' | 'result' | 'recovery';
}>();
const { locale } = useLocale();
const figures = computed(() =>
    artifacts.filter(
        (entry) =>
            entry.topic === props.topic &&
            entry.section === props.section &&
            entry.locale === locale.value,
    ),
);
</script>

<template>
    <figure
        v-for="figure in figures"
        :key="figure.id"
        :data-capture-id="figure.id"
        class="my-5 grid min-w-0 gap-2"
    >
        <img
            :src="`/images/help/${figure.crop.file}`"
            :alt="$t(`help.figures.${figure.key}.alt`)"
            :width="figure.crop.rect.width"
            :height="figure.crop.rect.height"
            loading="lazy"
            decoding="async"
            class="h-auto max-w-full rounded-lg border border-border"
        />
        <figcaption class="text-sm leading-6 text-muted-foreground">
            {{ $t(`help.figures.${figure.key}.caption`) }}
            <a
                :href="`/images/help/${figure.crop.file}`"
                :aria-label="
                    $t('help.common.openScreenshotFor', {
                        description: $t(`help.figures.${figure.key}.alt`),
                    })
                "
                class="ms-1 text-primary underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >{{
                    $t('help.common.openScreenshot')
                }}</a
            >
        </figcaption>
    </figure>
</template>
