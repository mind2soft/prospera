import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCurrentProfile } from '@/composables/useCurrentProfile';
import { useLocale } from '@/composables/useLocale';
import { formatMoney } from '@/lib/budget';

/**
 * Formats the guides' fixed example amounts: in the active profile's
 * currency when available, else the locale's example currency
 * (`onboarding.example.currency`).
 */
export function useExampleMoney() {
    const { t } = useI18n();
    const { locale } = useLocale();
    const { currentProfile } = useCurrentProfile();
    const currency = computed(
        () =>
            currentProfile.value?.currency ?? t('onboarding.example.currency'),
    );

    return {
        currency,
        format: (amount: number): string =>
            formatMoney(amount, currency.value, locale.value),
    };
}
