<script setup lang="ts">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useConvertProfileCurrency } from '@/composables/profileQueries';
import { useLocale } from '@/composables/useLocale';
import { ApiError, errorMessage } from '@/lib/api';
import { currencyName } from '@/lib/budget';
import { normalizeConversionRate } from '@/lib/currencyConversion';
import type { FinancialProfile } from '@/types';

const { profile, supportedCurrencies } = defineProps<{
    profile: FinancialProfile;
    supportedCurrencies: string[];
}>();

const { t } = useI18n();
const { locale } = useLocale();
const conversion = useConvertProfileCurrency();
const open = ref(false);
const currency = ref<string>();
const rate = ref('1');
const confirmed = ref(false);
const rateError = ref<string>();
const currencyError = ref<string>();
const submitError = ref<string>();
const choices = computed(() =>
    supportedCurrencies.filter((code) => code !== profile.currency),
);
const pending = computed(
    () => conversion.isPending.value || conversion.isSuccess.value,
);

const setOpen = (value: boolean) => {
    if (pending.value) {
        return;
    }
    if (value) {
        currency.value = undefined;
        rate.value = '1';
        confirmed.value = false;
        rateError.value = undefined;
        currencyError.value = undefined;
        submitError.value = undefined;
    }
    open.value = value;
};

const submit = () => {
    if (pending.value || !currency.value || !confirmed.value) {
        return;
    }
    const decimal = normalizeConversionRate(rate.value);
    rateError.value = undefined;
    currencyError.value = undefined;
    submitError.value = undefined;
    if (decimal === null) {
        rateError.value = t('settings.profiles.conversion.invalidRate');
        return;
    }
    conversion.mutate(
        {
            profileId: profile.id,
            currency: currency.value,
            revision: profile.currency_revision,
            rate: decimal,
        },
        {
            onError: (error) => {
                if (error instanceof ApiError) {
                    rateError.value = error.errors.rate?.[0];
                    currencyError.value = error.errors.currency?.[0];
                }
                if (!rateError.value && !currencyError.value) {
                    submitError.value = errorMessage(
                        error,
                        t('settings.profiles.somethingWentWrong'),
                    );
                }
            },
        },
    );
};
</script>

<template>
    <Dialog :open="open" @update:open="setOpen">
        <DialogTrigger as-child>
            <Button variant="outline" size="sm">{{
                $t('settings.profiles.conversion.action')
            }}</Button>
        </DialogTrigger>
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{
                    $t('settings.profiles.conversion.action')
                }}</DialogTitle>
                <DialogDescription>{{
                    $t('settings.profiles.conversion.description', {
                        name: profile.name,
                    })
                }}</DialogDescription>
            </DialogHeader>
            <form
                class="grid gap-4"
                :aria-busy="pending"
                @submit.prevent="submit"
            >
                <div class="grid gap-2">
                    <Label for="conversion-currency">{{
                        $t('settings.profiles.conversion.newCurrency')
                    }}</Label>
                    <Select
                        v-model="currency"
                        :disabled="pending"
                        @update:model-value="confirmed = false"
                    >
                        <SelectTrigger
                            id="conversion-currency"
                            class="w-full font-currency"
                        >
                            <SelectValue
                                :placeholder="
                                    $t(
                                        'settings.profiles.conversion.chooseCurrency',
                                    )
                                "
                            />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem
                                v-for="code in choices"
                                :key="code"
                                :value="code"
                                class="font-currency"
                            >
                                {{ code }} — {{ currencyName(code, locale) }}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                    <InputError
                        for="conversion-currency"
                        :message="currencyError"
                    />
                </div>
                <div v-if="currency" class="grid gap-2">
                    <Label for="conversion-rate">{{
                        $t('settings.profiles.conversion.rate')
                    }}</Label>
                    <div
                        class="flex flex-wrap items-center gap-2 font-currency"
                    >
                        <span>1 {{ profile.currency }}</span>
                        <span aria-hidden="true">→</span>
                        <Input
                            id="conversion-rate"
                            v-model="rate"
                            inputmode="decimal"
                            maxlength="37"
                            class="w-28 font-currency tabular-nums"
                            aria-describedby="conversion-from conversion-to conversion-hint"
                            :disabled="pending"
                            @update:model-value="confirmed = false"
                        />
                        <span id="conversion-to">{{ currency }}</span>
                        <span id="conversion-from" class="sr-only">{{
                            $t('settings.profiles.conversion.perUnit', {
                                currency: profile.currency,
                            })
                        }}</span>
                    </div>
                    <p
                        id="conversion-hint"
                        class="text-sm text-muted-foreground"
                    >
                        {{ $t('settings.profiles.conversion.hint') }}
                    </p>
                    <InputError for="conversion-rate" :message="rateError" />
                </div>
                <Label
                    v-if="currency"
                    for="conversion-confirmed"
                    class="flex min-h-11 items-start gap-3"
                >
                    <Checkbox
                        id="conversion-confirmed"
                        v-model="confirmed"
                        :disabled="pending"
                    />
                    <span>{{
                        $t('settings.profiles.conversion.confirm')
                    }}</span>
                </Label>
                <InputError :message="submitError" />
                <DialogFooter>
                    <Button
                        type="button"
                        variant="ghost"
                        :disabled="pending"
                        @click="setOpen(false)"
                        >{{
                            $t('common.actions.cancel')
                        }}</Button
                    >
                    <Button
                        type="submit"
                        :disabled="pending || !currency || !confirmed"
                        >{{
                            $t('settings.profiles.conversion.action')
                        }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
