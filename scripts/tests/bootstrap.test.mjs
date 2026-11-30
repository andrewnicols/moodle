// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {copyFileSync, cpSync, mkdirSync, mkdtempSync, readFileSync, rmSync} from 'node:fs';
import path from 'node:path';
import {test} from 'node:test';
import {fileURLToPath} from 'node:url';

const scriptsDir = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const projectDir = path.dirname(scriptsDir);

test('Bootstrap bundles use portable external module specifiers', (t) => {
    const root = mkdtempSync(path.join(scriptsDir, 'bootstrap-test-'));
    t.after(() => rmSync(root, {recursive: true, force: true}));

    mkdirSync(path.join(root, 'scripts', 'packages'), {recursive: true});
    mkdirSync(path.join(root, 'node_modules'), {recursive: true});
    mkdirSync(path.join(root, 'lib'), {recursive: true});
    cpSync(path.join(scriptsDir, 'lib'), path.join(root, 'scripts', 'lib'), {recursive: true});
    cpSync(path.join(projectDir, 'node_modules', 'bootstrap'), path.join(root, 'node_modules', 'bootstrap'), {recursive: true});
    copyFileSync(
        path.join(scriptsDir, 'packages', 'update-bootstrap.mjs'),
        path.join(root, 'scripts', 'packages', 'update-bootstrap.mjs'),
    );
    copyFileSync(path.join(projectDir, 'npm-shrinkwrap.json'), path.join(root, 'npm-shrinkwrap.json'));
    copyFileSync(path.join(projectDir, 'lib', 'thirdpartylibs.xml'), path.join(root, 'lib', 'thirdpartylibs.xml'));

    const run = `
        import path from 'node:path';
        const srcDir = path.join(process.cwd(), 'node_modules', 'bootstrap', 'js', 'src');
        const relative = path.relative;
        path.relative = (from, to) => from === srcDir ? relative(from, to).replaceAll('/', '\\\\') : relative(from, to);
        const {init} = await import('./scripts/packages/update-bootstrap.mjs');
        await init();
    `;
    execFileSync(process.execPath, ['--input-type=module', '-e', run], {cwd: root, stdio: 'pipe'});

    for (const file of ['bootstrap.js', 'bootstrap.dev.js']) {
        const bundle = readFileSync(path.join(root, 'lib', 'bundles', 'bootstrap', 'js', file), 'utf8');
        assert.ok(bundle.includes('./dom/data.js'));
        assert.ok(bundle.includes('./util/index.js'));
        assert.ok(!bundle.includes('./dom\\\\'));
        assert.ok(!bundle.includes('./util\\\\'));
    }
});
