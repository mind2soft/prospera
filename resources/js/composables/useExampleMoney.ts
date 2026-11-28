import { useLocale } from '@/composables/useLocale';
import { formatMoney } from '@/lib/budget';

/**
 * The tutorials describe a fictional CAD profile, not the reader's account.
 * The locale changes the formatting, never the example's denomination.
 */
export function useExampleMoney() {
    const { locale } = useLocale();

    return {
        format: (amount: number): string =>
            formatMoney(amount, 'CAD', locale.value),
    };
}
