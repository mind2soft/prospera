import { describe, expect, it } from 'vitest';
import en from '@/locales/en/help.json';
import fr from '@/locales/fr/help.json';

function messageSignature(messages: object): unknown {
    return Object.fromEntries(
        Object.entries(messages).map(([key, value]) => [
            key,
            typeof value === 'string'
                ? (value.match(/\{\w+\}/g) ?? []).sort()
                : messageSignature(value),
        ]),
    );
}

describe('help catalogs', () => {
    it('has matching English and French message keys and parameters', () => {
        expect(messageSignature(fr.help)).toEqual(messageSignature(en.help));
    });
});
