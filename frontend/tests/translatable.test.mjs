import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import test from 'node:test';
import { parse } from '@babel/parser';
import traverseModule from '@babel/traverse';
import { __, _n, sprintf, withElements } from '../src/i18n.js';

const traverse = traverseModule.default || traverseModule;
const src = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../src');
const SHOWN_ATTRIBUTES = /^(aria-label|title|placeholder|label|hint|alt|intro|heading|description)$/;
const VERBATIM_ELEMENTS = /^(code|style)$/;
// The same in every language: names, what people type, and examples of addresses.
const VERBATIM = /^(Google|Maps|tour|https?:.*|\[.*|\{\{.*)$/;
const isText = (value) => /[A-Za-z]{2}/.test(value) && !VERBATIM.test(value.trim());

test('the texts in the markup can be translated', () => {
  const found = [];
  for (const file of readdirSync(src, { recursive: true }).filter((name) => /\.jsx?$/.test(name))) {
    const code = readFileSync(path.join(src, file), 'utf8');
    const report = (node, text) => found.push(`${file.replaceAll('\\', '/')}:${node.loc.start.line} ${text.trim()}`);
    traverse(parse(code, { sourceType: 'module', plugins: ['jsx'] }), {
      JSXText({ node, parent }) {
        if (isText(node.value) && !VERBATIM_ELEMENTS.test(parent.openingElement?.name.name)) report(node, node.value);
      },
      JSXAttribute({ node }) {
        if (SHOWN_ATTRIBUTES.test(node.name.name) && node.value?.type === 'StringLiteral' && isText(node.value.value)) report(node, node.value.value);
      },
    });
  }
  assert.deepEqual(found, [], 'wrap these in __() from src/i18n.js');
});

test('texts keep their values and elements in place', () => {
  assert.equal(sprintf(_n('%d stop', '%d stops', 2), 2), '2 stops');
  assert.equal(sprintf(__('%2$s after %1$s'), 'a', 'b'), 'b after a');
  const [before, link, , after] = withElements('Read <link>the help</link> first.', { link: { $$typeof: Symbol.for('react.transitional.element'), type: 'a', props: { href: '#' }, key: null } });
  assert.deepEqual([before, link.type, link.props.href, link.props.children, after], ['Read ', 'a', '#', 'the help', ' first.']);
  assert.deepEqual(withElements('Help for <b>me</b>', { link: null }), ['Help for <b>me</b>']);
});
