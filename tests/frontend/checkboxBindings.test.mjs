import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import test from 'node:test';

/*
 * Reka UI 2 checkboxes bind through modelValue / update:modelValue. The old
 * Radix-Vue `checked` API is silently ignored: the box never reflects state
 * and toggling never updates it. Guard every <Checkbox> in the app.
 */
const root = join(import.meta.dirname, '..', '..', 'resources', 'js');
const OBSOLETE =
    /(?:v-model:checked|:checked|@update:checked|v-on:update:checked|:?default-checked|\bchecked)\s*=/;

function vueFiles(dir) {
    return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
        const path = join(dir, entry.name);

        if (entry.isDirectory()) {
            return vueFiles(path);
        }

        return entry.name.endsWith('.vue') ? [path] : [];
    });
}

function checkboxTags(source) {
    // Opening tags only; attributes may span several lines.
    return source.match(/<Checkbox\b[^>]*?\/?>/gs) ?? [];
}

test('no Reka <Checkbox> uses the obsolete checked API', () => {
    const offenders = vueFiles(root).flatMap((file) =>
        checkboxTags(readFileSync(file, 'utf8'))
            .filter((tag) => OBSOLETE.test(tag))
            .map(
                (tag) => `${relative(root, file)}: ${tag.replace(/\s+/g, ' ')}`,
            ),
    );

    assert.deepEqual(offenders, []);
});

test('the guard recognises obsolete and current bindings', () => {
    const flagged = (tag) => checkboxTags(tag).some((t) => OBSOLETE.test(t));

    assert.equal(flagged('<Checkbox v-model:checked="form.a" />'), true);
    assert.equal(
        flagged('<Checkbox\n  :checked="a"\n  @update:checked="x"\n/>'),
        true,
    );
    assert.equal(flagged('<Checkbox v-model="form.a" />'), false);
    assert.equal(
        flagged('<Checkbox :model-value="a" @update:model-value="set" />'),
        false,
    );
});
