import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import {
    copyFileSync,
    mkdirSync,
    readdirSync,
    readFileSync,
    writeFileSync,
} from 'node:fs';
import { cropHelpImage, matchesHelpCrop } from '../e2e/help-docs/crop.mjs';

const raw = 'e2e/.out/help-docs';
const images = 'public/images/help';
const approved = 'resources/js/lib/help-artifacts.json';
const json = (file) => JSON.parse(readFileSync(file, 'utf8'));
const definitions = json('e2e/help-docs/captures.json');
const { domain, keys, names } = json('e2e/help-docs/scenarios.json');
const locales = Object.keys(names);
const viewport = { width: 1440, height: 900 };
const topics = ['envelopes', 'ledgers', 'transactions', 'budgets'];
const sections = ['before', 'steps', 'result', 'recovery'];
const catalogs = Object.fromEntries(
    locales.map((locale) => [
        locale,
        json(`resources/js/locales/${locale}/help.json`).help,
    ]),
);
const expected = new Map();
const write = (path, value) =>
    writeFileSync(path, `${JSON.stringify(value, null, 4)}\n`);
const sha256 = (data) => createHash('sha256').update(data).digest('hex');
const copyHash = ({ alt, caption }) => sha256(JSON.stringify([alt, caption]));

for (const definition of definitions) {
    const { id, key, route, scenario, section, step, topic } = definition;
    assert(
        /^[a-z]+_[a-z-]+_\d{2}-[a-z-]+$/.test(id),
        `Invalid capture ID: ${id}`,
    );
    assert(
        id.split('_')[1] === scenario && keys.includes(scenario),
        `Unknown or inconsistent scenario for ${id}`,
    );
    assert(
        ['/envelopes', '/ledger', '/budget'].includes(route) && step.trim(),
        `Invalid capture route or step for ${id}`,
    );
    assert(
        topics.includes(topic) && sections.includes(section),
        `Unknown help section for ${id}`,
    );
    for (const locale of locales) {
        const localizedId = `${id}.${locale}`;
        assert(
            !expected.has(localizedId),
            `Duplicate capture ID: ${localizedId}`,
        );
        const text = catalogs[locale].figures[key];
        for (const field of ['alt', 'caption']) {
            assert(
                typeof text?.[field] === 'string' &&
                    text[field].trim() &&
                    !/[<>]/.test(text[field]),
                `Missing or invalid ${field} for ${localizedId}`,
            );
        }
        expected.set(localizedId, {
            ...definition,
            id: localizedId,
            locale,
            account: `${locale}-${scenario}@${domain}`,
            copySha256: copyHash(text),
        });
    }
}
const figureKeys = definitions.map(({ key }) => key).sort();
assert.equal(
    new Set(figureKeys).size,
    figureKeys.length,
    'Duplicate figure message key',
);
for (const locale of locales)
    assert.deepEqual(
        Object.keys(catalogs[locale].figures).sort(),
        figureKeys,
        `Unused figure copy in ${locale}`,
    );
for (const key of keys)
    assert(
        definitions.some(({ scenario }) => scenario === key),
        `Missing capture for ${key}`,
    );
for (const topic of topics)
    assert(
        definitions.some((definition) => definition.topic === topic),
        `Missing capture for ${topic}`,
    );

function checkPng(path, hash, width, height) {
    const png = readFileSync(path);
    assert.equal(
        png.subarray(0, 8).toString('hex'),
        '89504e470d0a1a0a',
        `Not a PNG: ${path}`,
    );
    assert.equal(png.readUInt32BE(16), width, `Width mismatch: ${path}`);
    assert.equal(png.readUInt32BE(20), height, `Height mismatch: ${path}`);
    assert.equal(sha256(png), hash, `Image does not match manifest: ${path}`);
    return png;
}

function validate(entries, directory, checkSources) {
    const files = new Set();
    const seen = new Set();
    assert(Array.isArray(entries), 'Expected a manifest array');
    for (const { source, crop, viewport: size, ...entry } of entries) {
        const { id, key, locale } = entry;
        assert(
            !seen.has(id) && expected.has(id),
            `Duplicate or unknown manifest ID: ${id}`,
        );
        seen.add(id);
        assert.deepEqual(
            entry,
            expected.get(id),
            `Stale or incorrect capture metadata: ${id}`,
        );
        assert.deepEqual(size, viewport, `Unexpected capture viewport: ${id}`);
        assert.equal(source.file, `${id}.png`);
        assert.equal(crop.file, `${id}.crop.png`);
        assert.equal(crop.source, source.file);
        assert.equal(crop.purpose, entry.step);
        assert(
            source.width === size.width &&
                Number.isInteger(source.height) &&
                source.height >= size.height,
            `Invalid source size: ${id}`,
        );
        assert.match(source.sha256, /^[a-f0-9]{64}$/);
        const { x, y, width, height } = crop.rect;
        assert(
            [x, y, width, height].every(Number.isInteger) &&
                x >= 0 &&
                y >= 0 &&
                width > 0 &&
                height > 0 &&
                x + width <= source.width &&
                y + height <= source.height,
            `Invalid crop: ${id}`,
        );
        assert(catalogs[locale].figures[key], `Missing localized copy: ${id}`);
        checkPng(`${directory}/${crop.file}`, crop.sha256, width, height);
        files.add(crop.file);
        if (checkSources) {
            const png = checkPng(
                `${directory}/${source.file}`,
                source.sha256,
                source.width,
                source.height,
            );
            assert.equal(
                sha256(cropHelpImage(png, crop.rect)),
                crop.sha256,
                `Crop does not match its source rectangle: ${id}`,
            );
            files.add(source.file);
        }
    }
    assert.equal(
        seen.size,
        expected.size,
        'Manifest does not contain every expected capture',
    );
    const actual = readdirSync(directory).filter((name) =>
        checkSources ? name.endsWith('.png') : true,
    );
    assert.deepEqual(
        actual.sort(),
        [...files].sort(),
        `Unreferenced or missing images in ${directory}`,
    );
}

const mode = process.argv[2];
switch (mode) {
    case 'collect': {
        const entries = [...expected].map(([id, { copySha256 }]) => ({
            ...json(`${raw}/${id}.json`),
            copySha256,
        }));
        validate(entries, raw, true);
        write(
            `${raw}/manifest.json`,
            entries.map((entry) => ({
                ...entry,
                copy: catalogs[entry.locale].figures[entry.key],
            })),
        );
        console.log(
            `Collected ${entries.length} source-linked captures in ${raw}`,
        );
        break;
    }
    case 'approve': {
        const selected = new Set(process.argv.slice(3));
        assert(
            selected.size > 0 &&
                [...selected].every((key) => figureKeys.includes(key)),
            'Pass the figure keys you reviewed in both languages',
        );
        const current = json(`${raw}/manifest.json`).map(
            ({ copy, ...entry }) => {
                assert.deepEqual(
                    copy,
                    catalogs[entry.locale].figures[entry.key],
                    `Recapture after changing figure copy: ${entry.id}`,
                );
                return entry;
            },
        );
        validate(current, raw, true);
        let previous = new Map();
        try {
            previous = new Map(
                json(approved).map((entry) => [entry.id, entry]),
            );
        } catch (error) {
            if (error.code !== 'ENOENT') throw error;
        }
        const entries = current.map((entry) =>
            selected.has(entry.key) ? entry : previous.get(entry.id),
        );
        assert(
            entries.every(Boolean),
            'Review all new figure IDs before approving',
        );
        mkdirSync(images, { recursive: true });
        for (const { key, crop } of entries) {
            if (selected.has(key))
                copyFileSync(`${raw}/${crop.file}`, `${images}/${crop.file}`);
        }
        write(approved, entries);
        validate(entries, images, false);
        console.log(
            'Updated selected screenshots. Review the tracked image and manifest diffs before commit.',
        );
        break;
    }
    case 'validate': {
        const entries = json(approved);
        validate(entries, images, false);
        if (process.argv.includes('--current')) {
            const current = json(`${raw}/manifest.json`).map(
                ({ copy, ...entry }) => {
                    assert.deepEqual(
                        copy,
                        catalogs[entry.locale].figures[entry.key],
                        `Stale figure copy: ${entry.id}`,
                    );
                    return entry;
                },
            );
            validate(current, raw, true);
            const currentById = new Map(
                current.map((entry) => [entry.id, entry]),
            );
            for (const { id, crop } of entries) {
                const { sha256: oldHash, ...oldMetadata } = crop;
                const { sha256: newHash, ...newMetadata } =
                    currentById.get(id).crop;
                assert.deepEqual(
                    oldMetadata,
                    newMetadata,
                    `Reviewed crop metadata differs from latest capture: ${id}`,
                );
                assert(
                    oldHash === newHash ||
                        matchesHelpCrop(
                            readFileSync(`${images}/${crop.file}`),
                            readFileSync(`${raw}/${crop.file}`),
                        ),
                    `Reviewed crop differs from latest capture: ${id}`,
                );
            }
        }
        console.log(`Validated ${entries.length} localized tutorial figures`);
        break;
    }
    default:
        throw new Error('Expected collect, approve, or validate');
}
