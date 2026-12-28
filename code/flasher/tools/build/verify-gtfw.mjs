import {readFile} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import flasher from '../../source/src/flasher.js';

try {
  const bytes = await readFile(process.argv[2]);
  await flasher.readGtfw(bytes, data => createHash('md5').update(data).digest('hex'));
} catch (error) {
  console.error(error.message);
  process.exitCode = 1;
}
