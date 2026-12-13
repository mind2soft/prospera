import { api, setResourceShare } from '@/lib/api';
import { browserTimeZone } from '@/lib/calendar';
import type { UnloadOptions } from '@/lib/unloadTransport';
import * as budgets from '@/routes/data/budgets';
import * as budgetEnvelopes from '@/routes/data/budgets/envelopes';
import * as budgetShares from '@/routes/data/budgets/shares';
import * as envelopes from '@/routes/data/envelopes';
import type { Budget, BudgetDetail, BudgetEnvelope } from '@/types';

export type EnvelopeOption = {
    id: number;
    name: string;
    direction: 'expense' | 'revenue';
    color: string;
    permission: 'owner' | 'contributor' | 'viewer' | 'none';
};

export type AddEnvelopeInput = {
    envelope_id: number;
    type: BudgetEnvelope['type'];
    amount: number;
};

export type CreateBudgetInput = {
    profile_id: number;
};

export const budgetApi = {
    list: (profileId: number): Promise<{ budgets: Budget[] }> =>
        api(budgets.index({ query: { profile_id: profileId } })),

    get: (id: number, profileId: number): Promise<{ budget: BudgetDetail }> =>
        api(budgets.show(id), { profileId }),

    create: (input: CreateBudgetInput): Promise<{ budget: BudgetDetail }> =>
        api(budgets.store(), { body: input, profileId: input.profile_id }),

    /**
     * Publishes for `month` (`Y-m`) — the month the confirmation named; the
     * server refuses if it is not the current month in `timezone`.
     */
    publish: (
        id: number,
        month: string,
        timezone: string | undefined = browserTimeZone(),
    ): Promise<{ budget: BudgetDetail }> =>
        api(budgets.publish(id), { body: { month, timezone } }),

    destroy: (id: number): Promise<void> => api(budgets.destroy(id)),

    clone: (id: number): Promise<{ budget: BudgetDetail }> =>
        api(budgets.clone(id)),

    addEnvelope: (
        id: number,
        input: AddEnvelopeInput,
        profileId: number,
    ): Promise<{ envelope: BudgetEnvelope }> =>
        api(budgetEnvelopes.store(id), { body: input, profileId }),

    updateEnvelope: (
        id: number,
        envelopeId: number,
        input: { amount: number; expected_revision: number },
        transport: UnloadOptions & { profileId?: number } = {},
    ): Promise<{ envelope: BudgetEnvelope }> =>
        // Only an unload-time flush (a `pagehide` save) may ride keepalive,
        // and even then only while the body fits the browser's keepalive
        // budget (lib/api.ts, issue #54): ordinary saves use a normal
        // request.
        api(budgetEnvelopes.update({ budget: id, envelopeId }), {
            body: input,
            profileId: transport.profileId,
            unload: transport.unload === true,
        }),

    removeEnvelope: (id: number, envelopeId: number): Promise<void> =>
        api(budgetEnvelopes.destroy({ budget: id, envelopeId })),

    setShare: (id: number, userId: number, permission: string): Promise<void> =>
        setResourceShare(
            {
                update: budgetShares.update({ budget: id, userId }),
                store: budgetShares.store(id),
            },
            userId,
            permission,
        ),

    removeShare: (id: number, userId: number): Promise<void> =>
        api(budgetShares.destroy({ budget: id, userId })),

    transferOwnership: (
        id: number,
        userId: number,
    ): Promise<{ budget: Budget }> =>
        api(budgets.transferOwnership(id), { body: { user_id: userId } }),

    envelopeOptions: (): Promise<{ envelopes: EnvelopeOption[] }> =>
        api(envelopes.index()),
};
