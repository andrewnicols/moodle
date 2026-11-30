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
import {copyFileSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {test} from 'node:test';
import {fileURLToPath} from 'node:url';
import {updateThirdPartyLibsXml} from '../lib/util/thirdpartylibs.mjs';

const scriptsDir = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

test('package updates work from a path containing URL-special characters', (t) => {
    const root = mkdtempSync(path.join(scriptsDir, 'update test #'));
    t.after(() => rmSync(root, {recursive: true, force: true}));

    const scripts = path.join(root, 'scripts');
    mkdirSync(path.join(scripts, 'lib'), {recursive: true});
    mkdirSync(path.join(scripts, 'packages'), {recursive: true});
    copyFileSync(path.join(scriptsDir, 'update-packages.mjs'), path.join(scripts, 'update-packages.mjs'));
    writeFileSync(
        path.join(scripts, 'lib', 'util.mjs'),
        `export const getRootDir = () => ${JSON.stringify(root)};\n`,
    );
    for (const name of ['alpha', 'beta']) {
        writeFileSync(
            path.join(scripts, 'packages', `update-${name}.mjs`),
            `export const init = async () => console.log('updated ${name}');\n`,
        );
    }

    const run = (...args) => execFileSync(
        process.execPath,
        [path.join(scripts, 'update-packages.mjs'), ...args],
        {encoding: 'utf8'},
    );

    const listed = run('--list');
    assert.match(listed, /alpha/);
    assert.match(listed, /beta/);

    const selected = run('beta');
    assert.match(selected, /updated beta/);
    assert.doesNotMatch(selected, /updated alpha/);

    const all = run();
    assert.match(all, /updated alpha/);
    assert.match(all, /updated beta/);
});

test('third-party metadata locations match Windows and POSIX paths', (t) => {
    const root = mkdtempSync(path.join(tmpdir(), 'moodle-thirdpartylibs-'));
    t.after(() => rmSync(root, {recursive: true, force: true}));

    const xmlPath = path.join(root, 'thirdpartylibs.xml');
    copyFileSync(path.join(scriptsDir, '..', 'lib', 'thirdpartylibs.xml'), xmlPath);

    updateThirdPartyLibsXml(root, path.win32.join('bundles', '@floating-ui', 'core.js'), '@floating-ui/core', '9.8.7');
    updateThirdPartyLibsXml(root, 'bundles/@floating-ui/dom.js', '@floating-ui/dom', '9.8.6');

    const xml = readFileSync(xmlPath, 'utf8');
    assert.match(
        xml,
        /<location>bundles\/@floating-ui\/core\.js<\/location>(?:(?!<\/library>)[\s\S])*?<version>9\.8\.7<\/version>/,
    );
    assert.match(
        xml,
        /<location>bundles\/@floating-ui\/dom\.js<\/location>(?:(?!<\/library>)[\s\S])*?<version>9\.8\.6<\/version>/,
    );
    assert.throws(() => updateThirdPartyLibsXml(root, 'bundles/missing', 'missing', '1.0.0'), /not found/);
});
