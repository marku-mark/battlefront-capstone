import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { parse } from '@vue/compiler-sfc';

test('homepage hero displays the original photograph in an accessible SVG', () => {
    const source = readFileSync(new URL('./Welcome.vue', import.meta.url), 'utf8');
    const { descriptor, errors } = parse(source);

    assert.deepEqual(errors, []);
    assert.match(descriptor.template.content, /<svg[^>]*role="img"[^>]*aria-label="White computer mouse with a finger hovering above it"/);
    assert.match(descriptor.template.content, /<image[^>]*href="\/images\/hero\/battlefront-mouse-finger\.webp"/);
    assert.match(descriptor.styles[0].content, /mask-image:\s*linear-gradient/);
    assert.match(descriptor.styles[0].content, /mask-composite:\s*intersect/);
});
