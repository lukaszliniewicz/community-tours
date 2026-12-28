import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const frontendRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const viteConfig = fs.readFileSync(path.join(frontendRoot, 'vite.config.js'), 'utf8');
const apiClientSource = fs.readFileSync(path.join(frontendRoot, 'src', 'api', 'client.js'), 'utf8');
const directorySource = fs.readFileSync(path.join(frontendRoot, 'src', 'DirectoryApp.jsx'), 'utf8');

test('Vite 8 uses native Rolldown configuration while preserving the prior browser floor', () => {
  assert.match(viteConfig, /\brolldownOptions\s*:/);
  assert.doesNotMatch(viteConfig, /\brollupOptions\s*:/);
  assert.match(viteConfig, /\bmanualChunks\s*\(/);
  assert.doesNotMatch(viteConfig, /\bcodeSplitting\s*:/);
  assert.match(viteConfig, /target:\s*\['chrome107', 'edge107', 'firefox104', 'safari16'\]/);
});

test('expected anonymous directory denial is structured and does not pollute error telemetry', () => {
  assert.match(apiClientSource, /class ApiError extends Error/);
  assert.match(apiClientSource, /status:\s*response\.status/);
  assert.match(directorySource, /err\?\.status === 401/);
  assert.match(
    directorySource,
    /if\s*\(loginRequired\)\s*\{[\s\S]*setTours\(null\);[\s\S]*\}\s*else\s*\{[\s\S]*console\.error/,
  );
});
