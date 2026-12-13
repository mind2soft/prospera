<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Public tier catalog (issue #153)
|--------------------------------------------------------------------------
|
| Single source of truth for what ships on each plan. The public /tiers
| page renders its comparison matrix from this catalog, and the #148
| entitlement gate keys off the same `entitlement` identifiers — so the
| public listing and the actual gating cannot drift apart.
|
| Shipping a new feature is a one-entry addition below: a locale-neutral
| `key`, the tiers it ships on, and its localized display name and
| description (English is the fallback locale, like every other localized
| string in the app). Features that gate on a paid entitlement carry the
| entitlement key in `entitlement`; free-tier features have none.
|
| The tier order here is the column order on the page (free first).
|
*/

return [
    'tiers' => [
        [
            'key' => 'free',
            'label' => [
                'en' => 'Free forever',
                'fr' => 'Niveau gratuit',
            ],
        ],
        [
            'key' => 'open',
            'label' => [
                'en' => 'Open',
                'fr' => 'Niveau ouvert',
            ],
        ],
    ],

    'features' => [
        [
            'key' => 'dashboard',
            'tiers' => ['free', 'open'],
            'name' => [
                'en' => 'Dashboard overview',
                'fr' => 'Tableau de bord',
            ],
            'description' => [
                'en' => 'Your envelopes, budgets and activity at a glance, in a dashboard you arrange yourself.',
                'fr' => 'Vos enveloppes, vos budgets et votre activité en un coup d\'œil, dans un tableau de bord que vous agenciez vous-même.',
            ],
        ],
        [
            'key' => 'budgets',
            'tiers' => ['free', 'open'],
            'name' => [
                'en' => 'Budgets',
                'fr' => 'Budgets',
            ],
            'description' => [
                'en' => 'Plan each month by splitting your income into envelopes; publish it or clone it when the month turns.',
                'fr' => 'Planifiez chaque mois en répartant vos revenus dans des enveloppes; publiez-le ou dupliquez-le quand le mois tourne.',
            ],
        ],
        [
            'key' => 'ledger',
            'tiers' => ['free', 'open'],
            'name' => [
                'en' => 'Ledger',
                'fr' => 'Grand livre',
            ],
            'description' => [
                'en' => 'Log expenses and revenues one line at a time — no double entry, no chart of accounts.',
                'fr' => 'Consignez vos dépenses et vos revenus ligne par ligne — pas de partie double, pas de plan comptable.',
            ],
        ],
        [
            'key' => 'envelopes',
            'tiers' => ['free', 'open'],
            'name' => [
                'en' => 'Envelopes',
                'fr' => 'Enveloppes',
            ],
            'description' => [
                'en' => 'Color-coded envelopes show what is left at a glance; when one is empty, you know it is time to stop.',
                'fr' => 'Les enveloppes colorées montrent ce qu\'il reste d\'un coup d\'œil; quand une est vide, vous savez qu\'il est temps de vous arrêter.',
            ],
        ],
        [
            'key' => 'scheduled_transactions',
            'tiers' => ['free', 'open'],
            'name' => [
                'en' => 'Scheduled transactions',
                'fr' => 'Transactions planifiées',
            ],
            'description' => [
                'en' => 'Routine payments post on schedule, with a reminder before they land.',
                'fr' => 'Les paiements courants s\'enregistrent à l\'échéancier, avec un rappel avant qu\'ils n\'arrivent.',
            ],
        ],
        [
            'key' => 'shared_finances',
            'tiers' => ['free', 'open'],
            'name' => [
                'en' => 'Shared finances',
                'fr' => 'Finances partagées',
            ],
            'description' => [
                'en' => 'Invite a partner or family into a shared profile, with owner, contributor and viewer roles per resource.',
                'fr' => 'Invitez un partenaire ou votre famille dans un profil partagé, avec des rôles de propriétaire, de contributeur et de lecteur pour chaque ressource.',
            ],
        ],
        [
            'key' => 'encryption',
            'tiers' => ['free', 'open'],
            'name' => [
                'en' => 'Encryption at rest',
                'fr' => 'Chiffrement au repos',
            ],
            'description' => [
                'en' => 'Your financial data is encrypted at rest, like every other Prospera surface.',
                'fr' => 'Vos données financières sont chiffrées au repos, comme sur toutes les surfaces de Prospera.',
            ],
        ],
        [
            'key' => 'notifications',
            'tiers' => ['free', 'open'],
            'name' => [
                'en' => 'Notifications',
                'fr' => 'Notifications',
            ],
            'description' => [
                'en' => 'Email reminders before scheduled payments and other moments worth knowing about.',
                'fr' => 'Des rappels par courriel avant les paiements planifiés et autres moments importants.',
            ],
        ],
        [
            'key' => 'api_access',
            'entitlement' => 'api.access',
            'tiers' => ['open'],
            'name' => [
                'en' => 'API access',
                'fr' => 'Accès API',
            ],
            'description' => [
                'en' => 'Personal API keys with fine-grained scopes, to script your transactions, envelopes, ledgers and budgets.',
                'fr' => 'Des clés d\'API personnelles à permissions fines, pour automatiser vos transactions, enveloppes, grands livres et budgets.',
            ],
        ],
    ],
];
