import {writeFile} from 'node:fs/promises';
import {join} from 'node:path';
import {pathToFileURL} from 'node:url';
import flasher from '../../source/src/flasher.js';
const {sha256} = flasher;
const expected = [[1,2,0x9000,0x5000],[1,0,0xe000,0x2000],[0,16,0x10000,0x410000],[0,17,0x420000,0x410000],[1,64,0x830000,0x460000,2],[1,130,0xc90000,0x360000],[1,3,0xff0000,0x10000]];
export async function image() {
  const bytes = new Uint8Array(96), view = new DataView(bytes.buffer);
  bytes[0]=0xe9; bytes[1]=1; bytes[3]=0x40; bytes[12]=9; bytes[23]=1;
  view.setUint16(17,65535,true); view.setUint32(24,0x40370000,true); view.setUint32(28,16,true);
  bytes.fill(5,32,48); bytes[63]=0xef;
  bytes.set(Buffer.from(await sha256(bytes.subarray(0,64)),'hex'),64);
  return bytes;
}
export async function factoryFiles() {
  const table = new Uint8Array(3072).fill(0xff), view = new DataView(table.buffer);
  for (const [i,[type,subtype,offset,size,flags=0]] of expected.entries()) {
    const at=i*32; table.fill(0,at,at+32); view.setUint16(at,0x50aa,true); table[at+2]=type;table[at+3]=subtype;
    view.setUint32(at+4,offset,true);view.setUint32(at+8,size,true);view.setUint32(at+28,flags,true);
    table.set(new TextEncoder().encode(['nvs','otadata','app0','app1','icu','config','coredump'][i]),at+12);
  }
  const files=new Map([['bootloader.bin',await image()],['partitions.bin',table],['otadata.bin',new Uint8Array(8192).fill(0xff)],['app.bin',await image()],['icu.bin',new Uint8Array([1,2,3,4])]]);
  return files;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  for (const [name, data] of await factoryFiles()) {
    await writeFile(join(process.argv[2], name === 'app.bin' ? 'firmware.bin' : name), data);
  }
}
