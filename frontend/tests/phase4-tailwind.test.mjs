import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = (file) => fs.readFileSync(path.join(repoRoot, file), 'utf8');
const packageJson = JSON.parse(read('package.json'));

test('Community Tours uses Tailwind 4 with the Vite integration', () => {
	assert.match(packageJson.devDependencies.tailwindcss, /^\^?4\./);
	assert.match(packageJson.devDependencies['@tailwindcss/vite'], /^\^?4\./);

	const viteConfig = read('vite.config.js');
	const config = read('tailwind.config.js');
	assert.match(viteConfig, /@tailwindcss\/vite/);
	assert.match(viteConfig, /tailwindcss\(\)/);
	assert.match(config, /important:\s*true/);
});

test('Community Tours Tailwind CSS imports scoped theme, preflight, and utilities', () => {
	const css = read('src/style.css');

	assert.match(css, /@layer\s+theme,\s*base,\s*components,\s*utilities;/);
	assert.match(css, /@import\s+"tailwindcss\/theme\.css"\s+layer\(theme\)/);
	assert.match(css, /@import\s+"tailwindcss\/preflight\.css"\s+layer\(base\)/);
	assert.match(css, /@import\s+"tailwindcss\/utilities\.css"\s+layer\(utilities\)/);
	assert.match(css, /@config\s+"..\/tailwind\.config\.js"/);
	assert.doesNotMatch(css, /@tailwind\s+(base|components|utilities)/);
	assert.doesNotMatch(css, /tailwindcss\/base/);
});

test('Community Tours no longer uses the old Tailwind PostCSS plugin path', () => {
	const postcss = read('postcss.config.js');
	const config = read('tailwind.config.js');

	assert.doesNotMatch(postcss, /tailwindcss\s*:/);
	assert.doesNotMatch(config, /corePlugins/);
});
