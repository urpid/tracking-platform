import test from 'node:test';
import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFile} from 'node:fs/promises';
import {runInNewContext} from 'node:vm';
import flasher from '../../source/src/flasher.js';
const {
  BOARD, UI_TEXT, readGtfw, detectLanguage, validateProvisioningInput, buildProvisioningCommand,
  finishFactoryInstall, FlasherSession, openSession,
  validatePackage: rawValidatePackage, validateImage, validatePartitions: rawValidatePartitions,
  encodeBackup, decodeBackup, sha256, hexFromText,
} = flasher;

const md5 = data => createHash('md5').update(data).digest('hex');
const validatePackage = (manifest,files) => rawValidatePackage(manifest,files,md5);
const validatePartitions = bytes => rawValidatePartitions(bytes,md5);
const info = {chip:BOARD.chip,flashSize:BOARD.flashSize,mac:'01:23:45:67:89:ab',revision:0};
import {factoryFiles, image} from '../fixtures/factory-fixture.mjs';

test('page does not request a missing favicon',async()=>{
  const html=await readFile(new URL('../../source/index.html',import.meta.url),'utf8');
  assert.match(html,/<link rel="icon" href="data:,">/);
});

test('opening index.html loads classic local scripts, defaults to English, and exposes setup fields', async () => {
  const html = await readFile(new URL('../../source/index.html', import.meta.url), 'utf8');
  assert.match(html, /^<!doctype html>\s*<html lang="en">/);
  assert.doesNotMatch(html, /<script[^>]*type="module"/);
  assert.match(html, /<input id="firmware-file" type="file" accept="\.gtfw" aria-label="Browse"/);
  for (const id of ['setup-pin', 'setup-pin-confirm', 'setup-ap-key', 'setup-ap-key-confirm', 'setup-wifi-ssid', 'setup-wifi-password']) {
    assert.match(html, new RegExp(`id="${id}"`));
  }
  const driver = await readFile(new URL('../../source/assets/vendor/esptool-js-0.7.1.js', import.meta.url), 'utf8');
  const context = {TextEncoder, TextDecoder, atob, btoa, console};
  runInNewContext(driver, context);
  assert.equal(typeof context.TrackingEspTool.ESPLoader, 'function');
  assert.equal(typeof context.TrackingEspTool.Transport, 'function');
});

async function fixture() {
  const files = await factoryFiles();
  const manifest={schema:1,board:BOARD.id,chip:BOARD.chip,flashSize:BOARD.flashSize,version:'test.1',images:{}};
  for (const [role,offset] of Object.entries({bootloader:0,partitions:0x8000,otadata:0xe000,app:0x10000,icu:0x830000})) {
    const file=`${role}.bin`, data=files.get(file); manifest.images[role]={file,offset,size:data.length,sha256:await sha256(data)};
  }
  return {manifest,files,pkg:await validatePackage(manifest,files)};
}
class FakeLoader {
  constructor() {
    this.flash=new Uint8Array(BOARD.flashSize).fill(0xff);this.reads=[];this.writes=[];this.digest=null;this.badRead=false;this.failWrite=false;this.closed=false;
    this.transport={setRTS:async level=>{this.rts=level;},read:async()=>{assert(this.digest,'A read must consume its trailing digest');const result=this.digest;this.digest=null;return result;},disconnect:async()=>{this.closed=true;}};
  }
  async readFlash(offset,size) {
    assert.equal(this.digest,null,'Previous trailing checksum was not consumed');
    this.reads.push([offset,size]); const bytes=this.flash.slice(offset,offset+size);
    this.digest=new Uint8Array(Buffer.from(md5(bytes),'hex')); if(this.badRead)this.digest[0]^=1;
    return bytes;
  }
  async writeFlash(options) {
    assert.equal(typeof options.calculateMD5Hash,'function','Flash verification must be enabled');
    assert.equal(options.flashMode,'keep');assert.equal(options.flashFreq,'keep');assert.equal(options.flashSize,'keep');
    this.writes.push(options);
    if(options.eraseAll)this.flash.fill(0xff);
    for(const [i,file] of options.fileArray.entries()) {
      const begin=Math.floor(file.address/4096)*4096,end=Math.ceil((file.address+file.data.length)/4096)*4096;
      this.flash.fill(0xff,begin,end);this.flash.set(file.data,file.address);
      options.reportProgress?.(i,file.data.length,file.data.length);
      if(this.failWrite)throw new Error('simulated verify failure');
      assert.equal(options.calculateMD5Hash(file.data),md5(this.flash.subarray(file.address,file.address+file.data.length)));
    }
  }
  async usesUsbOtg() {return false;}
  async after(mode, usbOtg) {assert.equal(mode,'hard_reset');assert.equal(usbOtg,false);assert.equal(this.rts,true);this.reset=true;}
}

test('package: all five correct images accepted; no hardware needed',async()=>{const {pkg}=await fixture();assert.equal(pkg.version,'test.1');});
test('package: changed byte rejected before any connection',async()=>{const {manifest,files}=await fixture();files.get('app.bin')[40]^=1;await assert.rejects(validatePackage(manifest,files),/SHA-256/);});
test('package: wrong addresses cannot reach settings sectors',async()=>{const {manifest,files}=await fixture();manifest.images.app.offset=0x9000;await assert.rejects(validatePackage(manifest,files),/Adresse/);});
test('package: missing, oversized and duplicate files rejected',async()=>{
  let f=await fixture();f.files.delete('app.bin');await assert.rejects(validatePackage(f.manifest,f.files),/fehlt/);
  f=await fixture();f.manifest.images.app.size=BOARD.flashSize;await assert.rejects(validatePackage(f.manifest,f.files),/Größe/);
  f=await fixture();f.manifest.images.app.file='bootloader.bin';await assert.rejects(validatePackage(f.manifest,f.files),/mehrfach/);
});
test('package: a stale OTA selection is rejected',async()=>{const f=await fixture();f.files.get('otadata.bin')[0]=0;f.manifest.images.otadata.sha256=await sha256(f.files.get('otadata.bin'));await assert.rejects(validatePackage(f.manifest,f.files),/gelöschte OTA/);});
test('images: chip, size, checksum, truncation and revision rejected',async()=>{
  let b=await image();b[12]=0;await assert.rejects(validateImage(b),/ESP32-S3/);
  b=await image();b[3]=0x20;await assert.rejects(validateImage(b),/16 MB/);
  b=await image();b[40]^=1;await assert.rejects(validateImage(b),/prüfsumme/);
  b=await image();b[80]^=1;await assert.rejects(validateImage(b),/SHA-256/);
  b=await image();await assert.rejects(validateImage(b.subarray(0,90)),/unvollständiges/);
  b=await image();b[15]=2;b.set(Buffer.from(await sha256(b.subarray(0,64)),'hex'),64);await assert.rejects(validateImage(b,0),/Chiprevision/);
});
test('partition changes and extra partitions are rejected',async()=>{
  const {files}=await fixture();const table=files.get('partitions.bin');table[4]^=1;assert.throws(()=>validatePartitions(table),/Partitionstabelle/);table[4]^=1;table[224]=0xaa;assert.throws(()=>validatePartitions(table),/Zusätzliche/);
});
test('install erases and writes all required areas; success follows verification',async()=>{
  const {pkg}=await fixture(),loader=new FakeLoader();loader.flash[0x9000]=0x55;const progress=[];
  const s=new FlasherSession(loader,info,md5,(message,p)=>progress.push(p));await s.install(pkg);
  assert.equal(loader.writes[0].eraseAll,true);assert.deepEqual(loader.writes[0].fileArray.map(f=>f.address),[0,0x8000,0xe000,0x10000,0x830000]);assert.equal(loader.flash[0x9000],0xff);assert.equal(progress.at(-1),100);assert.equal(loader.reset,undefined);
});
test('checksum mismatch aborts read, closes connection, produces no backup',async()=>{
  const loader=new FakeLoader();loader.badRead=true;const s=new FlasherSession(loader,info,md5);await assert.rejects(s.backup(),/Prüfsummenfehler/);assert.equal(loader.reads.length,1);assert.equal(loader.closed,true);await assert.rejects(s.backup(),/Geräteverbindung/);
});
test('write verification failure never reports success',async()=>{
  const {pkg}=await fixture(),loader=new FakeLoader();loader.failWrite=true;const progress=[];
  const s=new FlasherSession(loader,info,md5,(_,p)=>progress.push(p));await assert.rejects(s.install(pkg),/verify failure/);assert(!progress.includes(100));assert.equal(s.connected,false);
});
test('complete backup uses bounded reads and round-trips exactly',async()=>{
  const loader=new FakeLoader();loader.flash[0x12345]=12;loader.flash[BOARD.flashSize-1]=77;
  const s=new FlasherSession(loader,info,md5);const result=await s.backup();const decoded=await decodeBackup(result.bytes);
  assert.equal(loader.reads.length,256);assert(loader.reads.every(([,n])=>n===65536));assert.equal(loader.digest,null);assert.deepEqual(decoded.data,loader.flash);assert.equal(decoded.metadata.mac,info.mac);assert.equal(loader.writes.length,0);
});
test('backup corruption, truncation and extra data are rejected',async()=>{
  const backup=await encodeBackup(new Uint8Array(BOARD.flashSize),info);
  const broken=backup.bytes.slice();broken[broken.length-1]^=1;await assert.rejects(decodeBackup(broken),/SHA-256/);
  await assert.rejects(decodeBackup(backup.bytes.subarray(0,backup.bytes.length-1)),/unvollständig/);
  const extra=new Uint8Array(backup.bytes.length+1);extra.set(backup.bytes);await assert.rejects(decodeBackup(extra),/zusätzliche/);
});
test('restore requires matching device and performs full verified write',async()=>{
  const bytes=new Uint8Array(BOARD.flashSize).fill(37);const backup=await encodeBackup(bytes,info);const decoded=await decodeBackup(backup.bytes);
  const wrong=new FakeLoader();await assert.rejects(new FlasherSession(wrong,{...info,mac:'aa:bb:cc:dd:ee:ff'},md5).restore(decoded),/anderen Tracker/);assert.equal(wrong.writes.length,0);
  const loader=new FakeLoader();await new FlasherSession(loader,info,md5).restore(decoded);assert.equal(loader.writes[0].eraseAll,true);assert.deepEqual(loader.flash,bytes);
});
test('parallel operations and disconnect during a transfer are blocked',async()=>{
  const loader=new FakeLoader(),s=new FlasherSession(loader,info,md5);let release;const pending=s.perform(()=>new Promise(resolve=>{release=resolve;}));
  await assert.rejects(s.backup(),/Geräteverbindung/);await assert.rejects(s.disconnect(),/läuft/);release();await pending;await s.disconnect(true);assert.equal(loader.reset,true);assert.equal(loader.closed,true);
});
test('connection: S3-specific revision, no tracing, security before stub; no real port',async()=>{
  const calls=[]; let settings={secure:false,encrypted:false,chip:'ESP32-S3',size:'16MB'};
  class Transport { constructor(port,tracing){assert.equal(port,'FAKE');assert.equal(tracing,false);} async disconnect(){calls.push('disconnect');} }
  class ESPLoader {
    constructor({transport}) { this.transport=transport;this.chip={CHIP_NAME:settings.chip,readMac:async()=>{calls.push('mac');return info.mac;},getChipRevision:async()=>{throw Error('wrong ESP32 registers');},getMajorChipVersion:async()=>1,getMinorChipVersion:async()=>2,postConnect:async()=>calls.push('postConnect')}; }
    async detectChip(){calls.push('detect');}
    async getSecurityInfo(){calls.push('security');return{parsedFlags:{SECURE_BOOT_EN:settings.secure},flashCryptCnt:settings.encrypted?1:0};}
    async runStub(){assert.equal(await this.chip.getChipRevision(this),102);calls.push('stub');}
    async changeBaud(){calls.push('baud');}
    async detectFlashSize(){calls.push('size');return settings.size;}
    flashSizeBytes(){return BOARD.flashSize;}
  }
  const s=await openSession('FAKE',()=>{},()=>{},{Transport,ESPLoader});assert.equal(s.info.revision,102);assert.deepEqual(calls,['detect','security','mac','postConnect','stub','baud','size']);
  for(const values of [{secure:true},{encrypted:true},{chip:'ESP32'},{size:undefined}]) {
    settings={secure:false,encrypted:false,chip:'ESP32-S3',size:'16MB',...values};calls.length=0;
    await assert.rejects(openSession('FAKE',()=>{},()=>{},{Transport,ESPLoader}));assert.equal(calls.at(-1),'disconnect');
    if(values.secure||values.encrypted||values.chip)assert(!calls.includes('stub'));
  }
});

test('partition labels and embedded MD5 are verified',async()=>{
  const {files}=await fixture();const table=files.get('partitions.bin');table[12]^=1;assert.throws(()=>validatePartitions(table),/Partitionsnamen/);table[12]^=1;
  table[224]=0xeb;table[225]=0xeb;table.set(Buffer.from(md5(table.subarray(0,224)),'hex'),240);
  validatePartitions(table);table[240]^=1;assert.throws(()=>validatePartitions(table),/MD5/);
});

async function gtfw(files, overrides = {}) {
  const app = files.get('app.bin'), boot = files.get('bootloader.bin'), table = files.get('partitions.bin');
  const icu = files.get('icu.bin');
  const factory = Buffer.concat([boot, table, files.get('otadata.bin'), icu]);
  const manifest = new TextEncoder().encode(JSON.stringify({
    format_version: 3, firmware_version: '0.2.0', icu_size: icu.length, icu_sha256: await sha256(icu), board_target: 'h707', board_revision: null,
    payload_size: app.length, payload_sha256: await sha256(app), bootloader_size: boot.length,
    partitions_size: table.length, factory_sha256: await sha256(factory), ...overrides
  }));
  const header = Buffer.from('47544657030100000000000000000000', 'hex');
  header.writeUInt32LE(manifest.length, 8);
  header.writeUInt32LE(app.length, 12);
  return new Uint8Array(Buffer.concat([header, manifest, app, factory]));
}

test('blank and previously used H707 both get a full erase and five verified images', async () => {
  const files = await factoryFiles();
  const pkg = await readGtfw(await gtfw(files), md5);
  assert.equal(pkg.version, '0.2.0');
  for (const initial of [0xff, 0x16]) {
    const loader = new FakeLoader();
    loader.flash.fill(initial);
    await new FlasherSession(loader, info, md5).install(pkg);
    const expected = new Uint8Array(BOARD.flashSize).fill(0xff);
    for (const [role, {offset}] of Object.entries(pkg.images)) expected.set(files.get(role + '.bin'), offset);
    assert.deepEqual(loader.flash, expected);
    assert.equal(loader.writes.length, 1);
    assert.equal(loader.writes[0].eraseAll, true);
  }
});

test('reject incomplete, corrupt, OTA-only and wrong-board packages before opening USB', async () => {
  const files = await factoryFiles();
  const valid = await gtfw(files);
  for (const at of [0, 4, 5, 6, 12, valid.length - 8193, valid.length - 1]) {
    const bad = valid.slice();
    bad[at] ^= 1;
    await assert.rejects(readGtfw(bad, md5));
  }
  const old = valid.slice(); old[4] = 1;
  await assert.rejects(readGtfw(old, md5), /Format 3/);
  for (const change of [{board_target:'other'}, {board_revision:'other'}, {payload_size:1},
    {firmware_version:'bad'}, {bootloader_size:-1}, {partitions_size:4097}]) {
    await assert.rejects(readGtfw(await gtfw(files, change), md5));
  }
  await assert.rejects(readGtfw(valid.subarray(0, -1), md5));
  files.get('otadata.bin')[0] = 0;
  await assert.rejects(readGtfw(await gtfw(files), md5), /OTA-Startdaten/);
});

test('restart pulses RTS before the bundled driver releases it, then closes the port', async () => {
  const driver = await readFile(new URL('../../source/assets/vendor/esptool-js-0.7.1.js', import.meta.url), 'utf8');
  const context = {TextEncoder, TextDecoder, atob, btoa, console, setTimeout};
  runInNewContext(driver, context);
  for (const usbOtg of [false, true]) {
    const signals = [];
    const transport = {
      getInfo: () => ({}),
      setRTS: async asserted => signals.push(asserted),
      disconnect: async () => signals.push('closed'),
    };
    const loader = new context.TrackingEspTool.ESPLoader({
      transport, baudrate: 460800, terminal: {clean() {}, write() {}, writeLine() {}},
    });
    loader.usesUsbOtg = async () => { signals.push('detect'); return usbOtg; };
    await new FlasherSession(loader, info, md5).disconnect(true);
    assert.deepEqual(signals, ['detect', true, false, 'closed']);
  }
});

test('validateProvisioningInput and buildProvisioningCommand enforce all H707 rules', () => {
  const base = {
    pin: '12345678', confirmPin: '12345678',
    apKey: 'my-secret-ap-key', confirmApKey: 'my-secret-ap-key',
    wifiSsid: '', wifiPassword: '',
  };
  const okNoWifi = validateProvisioningInput(base, 'en');
  assert.equal(okNoWifi.ok, true);
  const cmdNoWifi = buildProvisioningCommand(okNoWifi.payload);
  assert.ok(cmdNoWifi.startsWith('USB_FACTORY_INSTALL_V2 ') && cmdNoWifi.endsWith('\n'));
  assert.deepEqual(JSON.parse(cmdNoWifi.slice('USB_FACTORY_INSTALL_V2 '.length, -1)), {
    pin: '12345678', ap_key: 'my-secret-ap-key', locale: 'en',
  });

  const okWifi = validateProvisioningInput({...base, wifiSsid: 'Büro-WLAN', wifiPassword: 'wifi-password-123'}, 'de');
  assert.equal(okWifi.ok, true);
  const parsedWifi = JSON.parse(buildProvisioningCommand(okWifi.payload).slice('USB_FACTORY_INSTALL_V2 '.length, -1));
  assert.deepEqual(parsedWifi, {
    pin: '12345678',
    ap_key: 'my-secret-ap-key',
    locale: 'de',
    wifi_ssid_hex: hexFromText('Büro-WLAN'),
    wifi_password_hex: hexFromText('wifi-password-123'),
  });

  assert.equal(validateProvisioningInput({...base, wifiPassword: 'a'.repeat(64).replace(/./g, 'f'), wifiSsid: 'Lab'}, 'en').ok, true);

  for (const [override, errorKey] of [
    [{pin: '1234567'}, 'errorPinInvalid'],
    [{pin: '1234567a', confirmPin: '1234567a'}, 'errorPinInvalid'],
    [{confirmPin: '87654321'}, 'errorPinMismatch'],
    [{apKey: '00000000', confirmApKey: '00000000'}, 'errorApKeyDefault'],
    [{apKey: 'short', confirmApKey: 'short'}, 'errorApKeyInvalid'],
    [{apKey: 'x'.repeat(64), confirmApKey: 'x'.repeat(64)}, 'errorApKeyInvalid'],
    [{apKey: 'bad\nkey12', confirmApKey: 'bad\nkey12'}, 'errorApKeyInvalid'],
    [{confirmApKey: 'different-key'}, 'errorApKeyMismatch'],
    [{wifiSsid: 'Home'}, 'errorWifiPairRequired'],
    [{wifiPassword: 'wifi-password-123'}, 'errorWifiPairRequired'],
    [{wifiSsid: 'a'.repeat(33), wifiPassword: 'wifi-password-123'}, 'errorWifiSsidInvalid'],
    [{wifiSsid: 'Home', wifiPassword: 'short'}, 'errorWifiPasswordInvalid'],
  ]) {
    const res = validateProvisioningInput({...base, ...override}, 'en');
    assert.equal(res.ok, false);
    assert.equal(res.errorKey, errorKey);
  }
  assert.equal(validateProvisioningInput(base, 'fr').errorKey, 'errorLocaleInvalid');
});

function serialPort(lines, leaveOpen = false) {
  const sent = [], encoder = new TextEncoder();
  return {
    sent,
    async open() {}, async close() { this.closed = true; },
    readable: new ReadableStream({start(controller) {
      for (const part of lines) controller.enqueue(encoder.encode(part));
      if (!leaveOpen) controller.close();
    }}),
    writable: new WritableStream({write(bytes) { sent.push(new TextDecoder().decode(bytes)); }}),
  };
}

test('V2 factory install sends payload once, parses SSID/IP, and optionally waits for STA IP', async () => {
  const noWifi = validateProvisioningInput({
    pin: '12345678', confirmPin: '12345678', apKey: 'my-secret-ap-key', confirmApKey: 'my-secret-ap-key',
  }, 'en').payload;
  for (const sdResult of ['complete', 'sd_unavailable']) {
    const port = serialPort([
      'USB_FACTORY_RE', 'ADY_V2\r\nUSB_FACTORY_READY_V2\n',
      'USB_FACTORY_SD_V2 ' + sdResult + '\n',
      'PORTAL_AP_SSID: Tracking-H707-a1b2c3\n',
      'PORTAL_ADDRESS: AP=192.168.4.1\n',
      'PORTAL_READY\n',
    ]);
    const result = await finishFactoryInstall(port, noWifi);
    assert.deepEqual(result, { sdResult, apName: 'Tracking-H707-a1b2c3', apIp: '192.168.4.1', staIp: '' });
    assert.deepEqual(port.sent, [buildProvisioningCommand(noWifi)]);
    assert(port.closed);
  }

  const withWifi = validateProvisioningInput({
    pin: '12345678', confirmPin: '12345678', apKey: 'my-secret-ap-key', confirmApKey: 'my-secret-ap-key',
    wifiSsid: 'HomeNet', wifiPassword: 'home-password',
  }, 'de').payload;
  const stages = [];
  const staPort = serialPort([
    'USB_FACTORY_READY_V2\n',
    'USB_FACTORY_SD_V2 complete\n',
    'PORTAL_AP_SSID: Tracking-H707-112233\n',
    'PORTAL_ADDRESS: AP=192.168.4.1\n',
    'PORTAL_READY\n',
    'PORTAL_ADDRESS: STA=192.168.2.99 AP=192.168.4.1\n',
  ]);
  const staResult = await finishFactoryInstall(staPort, withWifi, { staWaitMs: 200, onStage: s => stages.push(s) });
  assert.deepEqual(staResult, { sdResult: 'complete', apName: 'Tracking-H707-112233', apIp: '192.168.4.1', staIp: '192.168.2.99' });
  assert.deepEqual(stages, ['waitingSta']);
  assert(staPort.closed);

  const timeoutStaPort = serialPort([
    'USB_FACTORY_READY_V2\n',
    'USB_FACTORY_SD_V2 complete\n',
    'PORTAL_AP_SSID: Tracking-H707-445566\n',
    'PORTAL_ADDRESS: AP=192.168.4.1\n',
    'PORTAL_READY\n',
  ], true);
  const timeoutStaResult = await finishFactoryInstall(timeoutStaPort, withWifi, { staWaitMs: 30 });
  assert.deepEqual(timeoutStaResult, { sdResult: 'complete', apName: 'Tracking-H707-445566', apIp: '192.168.4.1', staIp: '' });
  assert(timeoutStaPort.closed);
});

test('no success on disconnect, error, format failure, missing SSID/IP or timeout', async () => {
  const provisioning = validateProvisioningInput({
    pin: '12345678', confirmPin: '12345678', apKey: 'my-secret-ap-key', confirmApKey: 'my-secret-ap-key',
  }, 'en').payload;
  for (const [lines, wait] of [
    [['USB_FACTORY_READY_V2\nUSB_FACTORY_SD_V2 sd_format_failed\nPORTAL_AP_SSID: Tracking-H707-abc\nPORTAL_ADDRESS: AP=192.168.4.1\nPORTAL_READY\n'], false],
    [['USB_FACTORY_READY_V2\nUSB_FACTORY_ERROR_V2 ap_key_invalid\n'], false],
    [['USB_FACTORY_READY_V2\nPORTAL_AP_SSID: Tracking-H707-abc\nPORTAL_ADDRESS: AP=192.168.4.1\nPORTAL_READY\n'], false],
    [['USB_FACTORY_READY_V2\nUSB_FACTORY_SD_V2 complete\nPORTAL_ADDRESS: AP=192.168.4.1\nPORTAL_READY\n'], false],
    [['USB_FACTORY_READY_V2\nUSB_FACTORY_SD_V2 complete\nPORTAL_AP_SSID: Tracking-H707-abc\nPORTAL_READY\n'], false],
    [['USB_FACTORY_READY_V2\nUSB_FACTORY_SD_V2 complete\n'], true],
    [['PORTAL_READY\n'], false],
  ]) {
    const port = serialPort(lines, wait);
    await assert.rejects(finishFactoryInstall(port, provisioning, { timeoutMs: 30 }));
    assert.equal(port.sent.length, lines[0].startsWith('USB_FACTORY_READY_V2') ? 1 : 0);
    assert(port.closed);
  }
});

test('detectLanguage prioritizes query, storage, cookie, navigator.languages, navigator.language, then en', async () => {
  const source = await readFile(new URL('../../source/src/flasher.js', import.meta.url), 'utf8');
  function detect({ search = '', stored = null, cookie = '', languages = [], language = '' }) {
    const context = {
      TextEncoder, TextDecoder, Uint8Array, DataView, URLSearchParams, crypto, console, setTimeout, clearTimeout,
      module: { exports: {} },
      location: { search },
      localStorage: { getItem: () => stored },
      document: { cookie },
      navigator: { languages, language },
      SparkMD5: { ArrayBuffer: { hash: () => '' } },
    };
    runInNewContext(source, context);
    return context.module.exports.detectLanguage();
  }
  assert.equal(detect({ search: '?lang=de', stored: 'en', cookie: 'tracking_locale=en', languages: ['en'] }), 'de');
  assert.equal(detect({ stored: 'de', cookie: 'tracking_locale=en', languages: ['en'] }), 'de');
  assert.equal(detect({ cookie: 'tracking_locale=de', languages: ['en'] }), 'de');
  assert.equal(detect({ languages: ['fr-FR', 'de-AT', 'en-US'] }), 'de');
  assert.equal(detect({ languages: ['fr-FR', 'es-ES'] }), 'en');
  assert.equal(detect({ language: 'de-DE' }), 'de');
  assert.equal(detect({}), 'en');
});

test('UI validates setup before USB, flashes V2 payload, shows AP SSID/IP, and clears secrets', async () => {
  const bytes = await gtfw(await factoryFiles());
  const port = serialPort([
    'USB_FACTORY_READY_V2\n',
    'USB_FACTORY_SD_V2 complete\n',
    'PORTAL_AP_SSID: Tracking-H707-aabbcc\n',
    'PORTAL_ADDRESS: AP=192.168.4.1\n',
    'PORTAL_READY\n',
  ]);
  const ids = [
    'flash', 'firmware-file', 'status', 'file-info', 'language', 'back-link',
    'setup-form', 'setup-error', 'install-result', 'result-ap-ssid', 'result-ap-url',
    'result-sta-row', 'result-sta-url', 'result-sta-note',
    'setup-pin', 'setup-pin-confirm', 'setup-ap-key', 'setup-ap-key-confirm',
    'setup-wifi-ssid', 'setup-wifi-password',
  ];
  const elements = Object.fromEntries(ids.map(id => [
    id,
    {
      files: [], value: '', hidden: true, disabled: false, attrs: {},
      setAttribute(name, value) { this.attrs[name] = value; },
      addEventListener(event, handler) { this[event] = handler; },
      focus() { this.focused = true; },
      reset() {
        for (const field of ['setup-pin', 'setup-pin-confirm', 'setup-ap-key', 'setup-ap-key-confirm', 'setup-wifi-ssid', 'setup-wifi-password']) {
          elements[field].value = '';
        }
      },
    },
  ]));
  const source = await readFile(new URL('../../source/src/flasher.js', import.meta.url), 'utf8');
  let portRequests = 0, consent = false, connections = 0;
  const loader = new FakeLoader();
  class Loader {
    constructor() {
      ++connections;
      this.chip = {CHIP_NAME: BOARD.chip, readMac: async () => info.mac,
        getMajorChipVersion: async () => 0, getMinorChipVersion: async () => 0};
      this.transport = loader.transport;
    }
    async detectChip() {} async runStub() {} async changeBaud() {}
    async getSecurityInfo() { return {parsedFlags:{},flashCryptCnt:0}; }
    async detectFlashSize() { return '16MB'; }
    flashSizeBytes() { return BOARD.flashSize; }
    async writeFlash(options) { return loader.writeFlash(options); }
    async usesUsbOtg() { return false; }
    async after(mode, usb) { return loader.after(mode, usb); }
  }
  const context = {
    TextEncoder, TextDecoder, Uint8Array, DataView, URLSearchParams, crypto, console, setTimeout, clearTimeout,
    document: { title: '', cookie: '', documentElement: { lang: 'en' }, getElementById: id => elements[id], querySelectorAll: () => [] },
    location: { protocol: 'file:', pathname: '/tmp/flasher/index.html', search: '' },
    navigator: { languages: ['en-US'], serial: { requestPort: async () => { ++portRequests; return port; } } },
    confirm: message => { assert.match(message, /internal flash/); assert.match(message, /SD card/); return consent; },
    SparkMD5: { ArrayBuffer: { hash: buffer => md5(new Uint8Array(buffer)) } },
    TrackingEspTool: { ESPLoader: Loader, Transport: class {} },
  };
  runInNewContext(source, context);
  const picker = elements['firmware-file'];
  picker.files = [{ name: 'firmware.gtfw', size: bytes.length, arrayBuffer: async () => bytes.buffer }];
  await picker.change();
  assert.equal(elements.flash.disabled, false);

  // Invalid setup blocks USB selection completely.
  elements['setup-pin'].value = '1234';
  await elements.flash.click();
  assert.equal(portRequests, 0);
  assert.equal(connections, 0);
  assert.equal(elements['setup-error'].hidden, false);
  assert.equal(elements['setup-error'].textContent, UI_TEXT.en.errorPinInvalid);
  assert.equal(elements['setup-pin'].focused, true);

  // Valid setup, cancelled confirm performs no erase.
  elements['setup-pin'].value = '12345678';
  elements['setup-pin-confirm'].value = '12345678';
  elements['setup-ap-key'].value = 'my-secret-ap-key';
  elements['setup-ap-key-confirm'].value = 'my-secret-ap-key';
  await elements.flash.click();
  assert.equal(portRequests, 1);
  assert.equal(connections, 0);

  consent = true;
  await elements.flash.click();
  assert.equal(loader.writes[0].eraseAll, true);
  assert.equal(loader.writes[0].fileArray.length, 5);
  assert.deepEqual(JSON.parse(port.sent[0].slice('USB_FACTORY_INSTALL_V2 '.length, -1)), {
    pin: '12345678', ap_key: 'my-secret-ap-key', locale: 'en',
  });
  assert.equal(elements['install-result'].hidden, false);
  assert.equal(elements['result-ap-ssid'].textContent, 'Tracking-H707-aabbcc');
  assert.equal(elements['result-ap-url'].textContent, 'http://192.168.4.1');
  assert.equal(elements['result-sta-row'].hidden, true);
  assert.equal(elements['result-sta-note'].hidden, true);
  assert.equal(elements['setup-pin'].value, '');
  assert.equal(elements['setup-ap-key'].value, '');
  assert.match(elements.status.textContent, /0\.2\.0.*SD card formatted/);
});

test('UI_TEXT has matching non-empty DE/EN keys and all HTML data-i18n labels exist', async () => {
  const html = await readFile(new URL('../../source/index.html', import.meta.url), 'utf8');
  assert.deepEqual(Object.keys(UI_TEXT.de).sort(), Object.keys(UI_TEXT.en).sort());
  for (const locale of ['de', 'en']) {
    for (const [key, value] of Object.entries(UI_TEXT[locale])) {
      assert.equal(typeof value, 'string', `${locale}.${key}`);
      assert.ok(value.length > 0, `${locale}.${key} empty`);
    }
  }
  for (const match of html.matchAll(/data-i18n(?:-aria)?="([^"]+)"/g)) {
    assert.ok(Object.hasOwn(UI_TEXT.en, match[1]), `Missing data-i18n key ${match[1]}`);
  }
});

test('language switcher updates UI texts and back link is shown only when hosted under /assets/flasher/', async () => {
  const source = await readFile(new URL('../../source/src/flasher.js', import.meta.url), 'utf8');
  async function mount(location, languages = ['en-US']) {
    const i18nNodes = ['heading', 'backToPlatform', 'browse'].map(key => ({dataset: {i18n: key}, textContent: ''}));
    const elements = Object.fromEntries(['flash', 'firmware-file', 'status', 'file-info', 'language', 'back-link',
      'setup-form', 'setup-error', 'install-result'].map(id => [
      id,
      {
        files: [], value: '', hidden: true, attrs: {},
        setAttribute(name, value) { this.attrs[name] = value; },
        addEventListener(event, handler) { this[event] = handler; },
      },
    ]));
    const doc = {
      title: '', cookie: '', documentElement: {lang: 'en'},
      getElementById: id => elements[id],
      querySelectorAll: selector => (selector === '[data-i18n]' ? i18nNodes : []),
    };
    const context = {
      TextEncoder, TextDecoder, Uint8Array, DataView, URLSearchParams, crypto, console, setTimeout, clearTimeout,
      document: doc, location, navigator: {languages, serial: {requestPort: async () => { throw Object.assign(new Error('cancel'), {name: 'NotFoundError'}); }}},
      confirm: () => false,
      SparkMD5: {ArrayBuffer: {hash: buffer => md5(new Uint8Array(buffer))}},
      TrackingEspTool: {ESPLoader: class {}, Transport: class {}},
    };
    runInNewContext(source, context);
    return {elements, i18nNodes, doc};
  }

  const localFile = await mount({protocol: 'file:', pathname: '/tmp/flasher/index.html', search: ''}, ['fr-FR']);
  assert.equal(localFile.elements['back-link'].hidden, true);
  assert.equal(localFile.doc.documentElement.lang, 'en');
  assert.equal(localFile.i18nNodes[0].textContent, UI_TEXT.en.heading);

  const hosted = await mount({protocol: 'https:', pathname: '/tracking/assets/flasher/', search: ''}, ['en-US']);
  assert.equal(hosted.elements['back-link'].hidden, false);
  hosted.elements.language.value = 'de';
  hosted.elements.language.change();
  assert.equal(hosted.doc.documentElement.lang, 'de');
  assert.equal(hosted.doc.title, UI_TEXT.de.pageTitle);
  assert.equal(hosted.i18nNodes[0].textContent, UI_TEXT.de.heading);
  assert.equal(hosted.elements['firmware-file'].attrs['aria-label'], UI_TEXT.de.browse);
  assert.equal(hosted.elements['file-info'].textContent, UI_TEXT.de.fileIdle);
  assert.equal(hosted.elements.status.textContent, UI_TEXT.de.readyUsb);
});
