<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { toast } from 'vue-sonner';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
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
import { Label } from '@/components/ui/label';
import { useMutation } from '@/composables/query';
import { useLocale } from '@/composables/useLocale';
import { ApiError, api, errorMessage } from '@/lib/api';
import { tiers } from '@/routes';
import { destroy, edit, store } from '@/routes/api-keys';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'settings.apiKeys.title', href: edit() }],
    },
});

/** The wire shape of a key (the spec's ApiKey schema): no key material. */
type ApiKeyRow = {
    id: number;
    name: string | null;
    prefix: string;
    scopes: string[];
    created_at: string | null;
    last_used_at: string | null;
    expires_at: string | null;
    revoked_at: string | null;
};

const props = defineProps<{
    keys: ApiKeyRow[];
    canManage: boolean;
    scopes: string[];
}>();

const { t } = useI18n();
const { locale } = useLocale();

const keys = ref<ApiKeyRow[]>([...props.keys]);

const isExpired = (key: ApiKeyRow): boolean =>
    key.revoked_at === null &&
    key.expires_at !== null &&
    new Date(key.expires_at).getTime() < Date.now();

const formatDate = (iso: string | null): string =>
    iso === null
        ? '—'
        : new Date(iso).toLocaleDateString(locale.value, {
              year: 'numeric',
              month: 'short',
              day: 'numeric',
          });

const formatDateTime = (iso: string | null): string =>
    iso === null
        ? '—'
        : new Date(iso).toLocaleString(locale.value, {
              year: 'numeric',
              month: 'short',
              day: 'numeric',
              hour: '2-digit',
              minute: '2-digit',
          });

// --- Creation ---------------------------------------------------------------

const newName = ref('');
const newScopes = ref<string[]>([]);
const newExpiresOn = ref('');
const fieldErrors = ref<Record<string, string[]>>({});

const toggleScope = (scope: string) => {
    const index = newScopes.value.indexOf(scope);

    if (index === -1) {
        newScopes.value.push(scope);
    } else {
        newScopes.value.splice(index, 1);
    }
};

/** The plaintext key, shown exactly once in the dialog below. */
const createdKey = ref<string | null>(null);

const create = useMutation({
    mutationFn: () =>
        api<{ key: string; apiKey: ApiKeyRow }>(store(), {
            body: {
                name: newName.value === '' ? null : newName.value,
                scopes: newScopes.value,
                expires_on:
                    newExpiresOn.value === '' ? null : newExpiresOn.value,
            },
        }),
    onSuccess: ({ key, apiKey }) => {
        createdKey.value = key;
        keys.value = [apiKey, ...keys.value];
        newName.value = '';
        newScopes.value = [];
        newExpiresOn.value = '';
        fieldErrors.value = {};
    },
    onError: (error) => {
        fieldErrors.value = error instanceof ApiError ? error.errors : {};
        toast.error(errorMessage(error, t('settings.apiKeys.createFailed')));
    },
});

// --- The one-time key dialog --------------------------------------------------

const copied = ref(false);

const copyKey = async () => {
    if (createdKey.value === null) {
        return;
    }

    try {
        await navigator.clipboard.writeText(createdKey.value);
        copied.value = true;
        setTimeout(() => (copied.value = false), 2000);
        // The icon swap alone is not announced.
        toast.success(t('settings.apiKeys.copied'));
    } catch {
        toast.error(t('settings.apiKeys.copyFailed'));
    }
};

// --- Revocation ----------------------------------------------------------------

/** The key awaiting revocation confirmation (null: no dialog). */
const revokeTarget = ref<ApiKeyRow | null>(null);

const revoke = useMutation({
    mutationFn: (id: number) =>
        api<{ apiKey: ApiKeyRow }>(destroy({ apiKey: id })),
    onSuccess: ({ apiKey }) => {
        keys.value = keys.value.map((key) =>
            key.id === apiKey.id ? apiKey : key,
        );
        revokeTarget.value = null;
        toast.success(t('settings.apiKeys.revokedToast'));
    },
    onError: (error) => {
        toast.error(errorMessage(error, t('settings.apiKeys.revokeFailed')));
    },
});
</script>

<template>
    <Head :title="$t('settings.apiKeys.title')" />

    <h1 class="sr-only">{{ $t('settings.apiKeys.title') }}</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            :title="$t('settings.apiKeys.title')"
            :description="$t('settings.apiKeys.description')"
        />

        <!-- Free-tier accounts: API access requires a plan (the endpoints
             refuse key management without the api.access entitlement). -->
        <Alert v-if="!canManage" data-test="api-keys-unavailable">
            <AlertTitle>
                {{ $t('settings.apiKeys.unavailableTitle') }}
            </AlertTitle>
            <AlertDescription>
                {{ $t('settings.apiKeys.unavailableDescription') }}
                <Link
                    :href="tiers()"
                    class="font-medium underline underline-offset-4"
                >
                    {{ $t('settings.apiKeys.unavailableAction') }}
                </Link>
            </AlertDescription>
        </Alert>

        <!-- The key list: masked (the non-secret prefix only), newest first. -->
        <Card class="gap-0 py-0">
            <CardContent class="p-0">
                <p
                    v-if="keys.length === 0"
                    class="p-4 text-sm text-muted-foreground"
                    data-test="api-keys-empty"
                >
                    {{ $t('settings.apiKeys.empty') }}
                </p>

                <div
                    v-for="key in keys"
                    :key="key.id"
                    class="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:justify-between"
                    :class="key.revoked_at === null ? '' : 'opacity-60'"
                    :data-test="`api-key-row-${key.id}`"
                >
                    <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium">
                                {{ key.name ?? $t('settings.apiKeys.unnamed') }}
                            </span>
                            <code
                                class="rounded bg-muted px-1.5 py-0.5 font-mono text-xs"
                            >
                                {{ key.prefix }}…
                            </code>
                            <Badge
                                v-if="key.revoked_at !== null"
                                variant="destructive"
                            >
                                {{ $t('settings.apiKeys.revoked') }}
                            </Badge>
                            <Badge
                                v-else-if="isExpired(key)"
                                variant="secondary"
                            >
                                {{ $t('settings.apiKeys.expired') }}
                            </Badge>
                        </div>

                        <div class="flex flex-wrap gap-1">
                            <Badge
                                v-for="scope in key.scopes"
                                :key="scope"
                                variant="outline"
                            >
                                {{ scope }}
                            </Badge>
                        </div>

                        <p class="text-xs text-muted-foreground">
                            {{ $t('settings.apiKeys.created') }}
                            {{ formatDate(key.created_at) }}
                            <span aria-hidden="true">·</span>
                            {{
                                key.last_used_at === null
                                    ? $t('settings.apiKeys.neverUsed')
                                    : `${$t('settings.apiKeys.lastUsed')} ${formatDateTime(key.last_used_at)}`
                            }}
                            <template v-if="key.expires_at !== null">
                                <span aria-hidden="true">·</span>
                                {{ $t('settings.apiKeys.expires') }}
                                {{ formatDate(key.expires_at) }}
                            </template>
                        </p>
                    </div>

                    <Button
                        v-if="canManage && key.revoked_at === null"
                        variant="outline"
                        size="sm"
                        :data-test="`api-key-revoke-${key.id}`"
                        @click="revokeTarget = key"
                    >
                        {{ $t('settings.apiKeys.revoke') }}
                    </Button>
                </div>
            </CardContent>
        </Card>

        <!-- Creation: label, scopes, optional expiry. -->
        <Card v-if="canManage">
            <CardHeader>
                <CardTitle>{{ $t('settings.apiKeys.createTitle') }}</CardTitle>
                <CardDescription>
                    {{ $t('settings.apiKeys.createDescription') }}
                </CardDescription>
            </CardHeader>
            <CardContent class="space-y-4">
                <div class="grid gap-2">
                    <Label for="api-key-name">
                        {{ $t('settings.apiKeys.nameLabel') }}
                    </Label>
                    <Input
                        id="api-key-name"
                        v-model="newName"
                        :placeholder="$t('settings.apiKeys.namePlaceholder')"
                        data-test="api-key-name"
                    />
                    <InputError
                        for="api-key-name"
                        :message="fieldErrors.name?.[0]"
                    />
                </div>

                <div class="grid gap-2">
                    <Label>{{ $t('settings.apiKeys.scopesLabel') }}</Label>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <div
                            v-for="scope in scopes"
                            :key="scope"
                            class="flex items-center gap-2"
                        >
                            <Checkbox
                                :id="`api-key-scope-${scope}`"
                                :model-value="newScopes.includes(scope)"
                                :data-test="`api-key-scope-${scope}`"
                                @update:model-value="toggleScope(scope)"
                            />
                            <Label
                                :for="`api-key-scope-${scope}`"
                                class="font-mono text-sm font-normal"
                            >
                                {{ scope }}
                            </Label>
                        </div>
                    </div>
                    <InputError
                        :message="
                            fieldErrors.scopes?.[0] ??
                            fieldErrors['scopes.0']?.[0]
                        "
                    />
                </div>

                <div class="grid gap-2">
                    <Label for="api-key-expires">
                        {{ $t('settings.apiKeys.expiresLabel') }}
                    </Label>
                    <Input
                        id="api-key-expires"
                        v-model="newExpiresOn"
                        type="date"
                        class="w-fit"
                        data-test="api-key-expires"
                    />
                    <p class="text-sm text-muted-foreground">
                        {{ $t('settings.apiKeys.expiresHint') }}
                    </p>
                    <InputError
                        for="api-key-expires"
                        :message="fieldErrors.expires_on?.[0]"
                    />
                </div>

                <Button
                    :disabled="create.isPending || newScopes.length === 0"
                    data-test="api-key-create"
                    @click="create.mutate()"
                >
                    {{
                        create.isPending
                            ? $t('settings.apiKeys.submitting')
                            : $t('settings.apiKeys.submit')
                    }}
                </Button>
            </CardContent>
        </Card>

        <!-- The full key, shown exactly once. -->
        <Dialog :open="createdKey !== null" @update:open="createdKey = null">
            <DialogContent class="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>
                        {{ $t('settings.apiKeys.keyOnceTitle') }}
                    </DialogTitle>
                    <DialogDescription>
                        {{ $t('settings.apiKeys.keyOnceWarning') }}
                    </DialogDescription>
                </DialogHeader>

                <code
                    class="block rounded-md bg-muted p-3 font-mono text-sm break-all"
                    data-test="api-key-plaintext"
                >
                    {{ createdKey }}
                </code>

                <DialogFooter>
                    <Button variant="outline" @click="copyKey">
                        {{
                            copied
                                ? $t('settings.apiKeys.copied')
                                : $t('settings.apiKeys.copy')
                        }}
                    </Button>
                    <Button data-test="api-key-done" @click="createdKey = null">
                        {{ $t('settings.apiKeys.done') }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <!-- Revocation confirmation. -->
        <Dialog
            :open="revokeTarget !== null"
            @update:open="revokeTarget = null"
        >
            <DialogContent class="sm:max-w-sm">
                <DialogHeader>
                    <DialogTitle>
                        {{ $t('settings.apiKeys.revokeConfirmTitle') }}
                    </DialogTitle>
                    <DialogDescription>
                        {{ $t('settings.apiKeys.revokeConfirmDescription') }}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button variant="outline" @click="revokeTarget = null">
                        {{ $t('common.actions.cancel') }}
                    </Button>
                    <Button
                        variant="destructive"
                        :disabled="revoke.isPending"
                        data-test="api-key-revoke-confirm"
                        @click="
                            revokeTarget !== null &&
                                revoke.mutate(revokeTarget.id)
                        "
                    >
                        {{ $t('settings.apiKeys.revokeConfirmAction') }}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
