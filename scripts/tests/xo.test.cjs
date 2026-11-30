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

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {test} = require('node:test');
const {lintTypescript} = require('../../.grunt/tasks/xo');

test('XO runs through Node with explicit targets and propagates failures', async(t) => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'moodle-xo-'));
    t.after(() => fs.rmSync(root, {recursive: true, force: true}));

    const cliDir = path.join(root, 'node_modules', 'xo', 'dist');
    const argsFile = path.join(root, 'args.json');
    fs.mkdirSync(cliDir, {recursive: true});
    fs.writeFileSync(
        path.join(cliDir, 'cli.js'),
        `require('fs').writeFileSync(${JSON.stringify(argsFile)}, JSON.stringify(process.argv.slice(2)));
        if (process.argv.includes('bad.ts')) process.exit(1);`,
    );
    const grunt = {moodleEnv: {gruntFilePath: root, reactSrc: ['default.ts']}};

    await lintTypescript(grunt, ['path with spaces.ts'], {fix: true});
    assert.deepEqual(JSON.parse(fs.readFileSync(argsFile, 'utf8')), ['--fix', 'path with spaces.ts']);

    await lintTypescript(grunt);
    assert.deepEqual(JSON.parse(fs.readFileSync(argsFile, 'utf8')), ['default.ts']);

    await lintTypescript(grunt, []);
    assert.deepEqual(JSON.parse(fs.readFileSync(argsFile, 'utf8')), ['default.ts']);

    await assert.rejects(lintTypescript(grunt, ['bad.ts']), /XO reported problems/);

    const manyTargets = Array.from({length: 24000}, (_, index) => `${index}-${'a'.repeat(65)}.ts`);
    await lintTypescript(grunt, manyTargets, {fix: true});
    assert.deepEqual(JSON.parse(fs.readFileSync(argsFile, 'utf8')), ['--fix', ...manyTargets]);
});
