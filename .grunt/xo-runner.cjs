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

const process = require('node:process');
const {pathToFileURL} = require('node:url');

// Receive XO's arguments over stdin to avoid platform command-line length limits.
process.stdin.setEncoding('utf8');
let input = '';
process.stdin.on('data', chunk => {
    input += chunk;
});
process.stdin.on('end', async() => {
    const [cli, ...args] = JSON.parse(input);
    process.argv = [process.execPath, cli, ...args];
    await import(pathToFileURL(cli).href);
});
