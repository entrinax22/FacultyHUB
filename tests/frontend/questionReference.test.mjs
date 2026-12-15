import assert from 'node:assert/strict';
import test from 'node:test';

import {
    sharedReference,
    withReference,
} from '../../resources/js/lib/questionReference.ts';

const block =
    'For items 36-37, refer to the code below.\n```python\nx = 1\n\nif x:\n    print(x)\n```';

test('the lead-in and code block are shared, the item itself is not', () => {
    assert.equal(sharedReference(`${block}\n36. What is printed?`), block);
    assert.equal(sharedReference('Read this.\n\nWho spoke?'), 'Read this.');
    assert.equal(sharedReference('What is 2 + 2?'), '');
});

test('copying keeps the indentation and happens only once', () => {
    const copied = withReference(`${block}\n36. First?`, '37. Second?');

    assert.equal(copied, `${block}\n\n37. Second?`);
    assert.equal(withReference(`${block}\n36. First?`, copied), copied);
    assert.equal(withReference('Plain question?', 'Next?'), 'Next?');
});
