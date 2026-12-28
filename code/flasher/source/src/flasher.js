"use strict";

// Hardware access occurs only after the user presses Flash and grants a port.
// No discovery, reset, HTTP call to a tracker or serial operation on page load.
const BOARD = Object.freeze({ id: 'h707', chip: 'ESP32-S3', chipId: 9, flashSize: 0x1000000 });
const IMAGE_RANGES = { bootloader: [0, 0x8000], partitions: [0x8000, 0x1000], otadata: [0xe000, 0x2000], app: [0x10000, 0x410000], icu: [0x830000, 0x460000] };
const PARTITIONS = [[1,2,0x9000,0x5000],[1,0,0xe000,0x2000],[0,16,0x10000,0x410000],[0,17,0x420000,0x410000],[1,64,0x830000,0x460000,2],[1,130,0xc90000,0x360000],[1,3,0xff0000,0x10000]];
const BACKUP_MAGIC = new TextEncoder().encode('TPFLASH1\n');
const BLOCK_SIZE = 65536;
const IPV4_PATTERN = /^(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?:\.(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)){3}$/;
const browserMd5 = bytes => globalThis.SparkMD5.ArrayBuffer.hash(bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset+bytes.byteLength));
const requireThat = (value, message) => { if (!value) throw new Error(message); };
const hex = bytes => Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
const sha256 = async bytes => hex(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes)));
const uintView = bytes => new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
const utf8Bytes = text => new TextEncoder().encode(text);
const hexFromText = text => hex(utf8Bytes(text));

function hasControlChars(text) {
  for (let i = 0; i < text.length; i++) {
    const code = text.charCodeAt(i);
    if (code < 32 || code === 127) return true;
  }
  return false;
}

function validateProvisioningInput(input, locale = 'en') {
  const pin = String(input?.pin ?? '');
  const confirmPin = String(input?.confirmPin ?? '');
  const apKey = String(input?.apKey ?? '');
  const confirmApKey = String(input?.confirmApKey ?? '');
  const wifiSsid = String(input?.wifiSsid ?? '');
  const wifiPassword = String(input?.wifiPassword ?? '');
  const selectedLocale = locale === 'de' ? 'de' : locale === 'en' ? 'en' : '';
  if (!selectedLocale) return { ok: false, field: 'language', errorKey: 'errorLocaleInvalid' };
  if (!/^[0-9]{8,32}$/.test(pin)) return { ok: false, field: 'pin', errorKey: 'errorPinInvalid' };
  if (pin !== confirmPin) return { ok: false, field: 'confirm_pin', errorKey: 'errorPinMismatch' };
  const apKeyBytes = utf8Bytes(apKey);
  if (apKey === '00000000') return { ok: false, field: 'ap_key', errorKey: 'errorApKeyDefault' };
  if (apKeyBytes.length < 8 || apKeyBytes.length > 63 || hasControlChars(apKey)) {
    return { ok: false, field: 'ap_key', errorKey: 'errorApKeyInvalid' };
  }
  if (apKey !== confirmApKey) return { ok: false, field: 'confirm_ap_key', errorKey: 'errorApKeyMismatch' };
  if ((wifiSsid === '') !== (wifiPassword === '')) {
    return { ok: false, field: wifiSsid === '' ? 'wifi_ssid' : 'wifi_password', errorKey: 'errorWifiPairRequired' };
  }
  let wifiSsidHex = '';
  let wifiPasswordHex = '';
  if (wifiSsid !== '') {
    const ssidBytes = utf8Bytes(wifiSsid);
    if (ssidBytes.length < 1 || ssidBytes.length > 32 || wifiSsid.includes('\0')) {
      return { ok: false, field: 'wifi_ssid', errorKey: 'errorWifiSsidInvalid' };
    }
    const passwordBytes = utf8Bytes(wifiPassword);
    const rawPsk = /^[0-9a-fA-F]{64}$/.test(wifiPassword);
    if (wifiPassword.includes('\0') || (!rawPsk && (passwordBytes.length < 8 || passwordBytes.length > 63))) {
      return { ok: false, field: 'wifi_password', errorKey: 'errorWifiPasswordInvalid' };
    }
    wifiSsidHex = hex(ssidBytes);
    wifiPasswordHex = hex(passwordBytes);
  }
  return {
    ok: true,
    payload: { pin, apKey, locale: selectedLocale, wifiSsidHex, wifiPasswordHex },
  };
}

function buildProvisioningCommand(payload) {
  requireThat(payload && typeof payload.pin === 'string' && typeof payload.apKey === 'string'
    && (payload.locale === 'de' || payload.locale === 'en'), 'Ungültige Einrichtungsdaten.');
  const check = validateProvisioningInput({
    pin: payload.pin,
    confirmPin: payload.pin,
    apKey: payload.apKey,
    confirmApKey: payload.apKey,
  }, payload.locale);
  requireThat(check.ok, 'Ungültige Einrichtungsdaten.');
  const wifiSsidHex = String(payload.wifiSsidHex ?? '');
  const wifiPasswordHex = String(payload.wifiPasswordHex ?? '');
  requireThat((wifiSsidHex === '') === (wifiPasswordHex === ''), 'Ungültige WLAN-Einrichtungsdaten.');
  const body = { pin: payload.pin, ap_key: payload.apKey, locale: payload.locale };
  if (wifiSsidHex !== '') {
    requireThat(/^(?:[0-9a-f]{2}){1,32}$/.test(wifiSsidHex)
      && /^(?:[0-9a-f]{2}){8,64}$/.test(wifiPasswordHex), 'Ungültige WLAN-Einrichtungsdaten.');
    body.wifi_ssid_hex = wifiSsidHex;
    body.wifi_password_hex = wifiPasswordHex;
  }
  return 'USB_FACTORY_INSTALL_V2 ' + JSON.stringify(body) + '\n';
}

async function validateImage(bytes, revision, flashRegion = false) {
  requireThat(bytes instanceof Uint8Array && bytes.length >= 24 && bytes[0] === 0xe9, 'Kein ESP-Firmwareimage. Ein OTA-Container wie GTFW kann nicht direkt über USB geflasht werden.');
  const view = uintView(bytes);
  requireThat(view.getUint16(12, true) === BOARD.chipId, 'Das Firmwareimage ist nicht für ESP32-S3 bestimmt.');
  requireThat((bytes[3] >> 4) === 4, 'Das Firmwareimage ist nicht für 16 MB Flash vorbereitet.');
  requireThat(bytes[1] > 0 && bytes[1] <= 16, 'Ungültige Segmentanzahl im Firmwareimage.');
  let end = 24, checksum = 0xef;
  for (let segment = 0; segment < bytes[1]; segment++) {
    requireThat(end + 8 <= bytes.length, 'Abgeschnittenes Firmwaresegment.');
    const length = view.getUint32(end + 4, true); end += 8;
    requireThat(end + length <= bytes.length, 'Abgeschnittene Firmwaredaten.');
    for (const byte of bytes.subarray(end, end + length)) checksum ^= byte;
    end += length;
  }
  const checksumAt = end | 15;
  requireThat(checksumAt < bytes.length && bytes[checksumAt] === checksum, 'ESP-Imageprüfsumme stimmt nicht.');
  const imageEnd = checksumAt + 1;
  requireThat(bytes[23] === 0 || bytes[23] === 1, 'Unbekanntes ESP-Imageformat.');
  const length = imageEnd + (bytes[23] === 1 ? 32 : 0);
  // A read of the bootloader partition also includes the space after the ESP image.
  requireThat(flashRegion ? bytes.length >= length : bytes.length === length, 'Unbekannte Zusatzdaten oder unvollständiges Firmwareimage.');
  if (bytes[23] === 1) requireThat(await sha256(bytes.subarray(0,imageEnd)) === hex(bytes.subarray(imageEnd, length)), 'ESP-Image-SHA-256 stimmt nicht.');
  if (revision !== undefined) {
    const minimum = Math.max(bytes[14] * 100, view.getUint16(15, true));
    const maximum = view.getUint16(17, true);
    requireThat(Number.isInteger(revision) && revision >= minimum && (maximum === 0 || maximum === 65535 || revision <= maximum), 'Das Firmwareimage passt nicht zur erkannten Chiprevision.');
  }
}

function validatePartitions(bytes, md5 = browserMd5) {
  requireThat(bytes instanceof Uint8Array && bytes.length >= PARTITIONS.length * 32 + 32, 'Partitionstabelle ist unvollständig.');
  const view = uintView(bytes);
  for (let i = 0; i < PARTITIONS.length; i++) {
    const at = i * 32, expected = PARTITIONS[i];
    const label = ['nvs','otadata','app0','app1','icu','config','coredump'][i];
    requireThat(bytes.subarray(at+12,at+28).every((b,j) => b === (j < label.length ? label.charCodeAt(j) : 0)), 'Falsche Partitionsnamen im H707-Layout.');
    requireThat(view.getUint16(at, true) === 0x50aa && bytes[at+2] === expected[0] && bytes[at+3] === expected[1] && view.getUint32(at+4, true) === expected[2] && view.getUint32(at+8, true) === expected[3] && view.getUint32(at+28, true) === (expected[4] || 0), 'Nicht unterstützte Partitionstabelle. Erwartet wird das H707-16-MB-Layout von TrackingPlatform.');
  }
  let at = PARTITIONS.length * 32;
  if (view.getUint16(at, true) === 0xebeb) {
    requireThat(bytes.subarray(at+2,at+16).every(b => b === 0xff) && hex(bytes.subarray(at+16,at+32)) === md5(bytes.subarray(0,at)), 'MD5 der Partitionstabelle stimmt nicht.');
    at += 32;
  }
  requireThat(bytes.subarray(at).every(b => b === 0xff), 'Zusätzliche Partitionen oder unbekannte Daten in der Partitionstabelle.');
}

async function validatePackage(manifest, files, md5 = browserMd5) {
  requireThat(manifest?.schema === 1 && manifest.board === BOARD.id && manifest.chip === BOARD.chip && manifest.flashSize === BOARD.flashSize, 'Das USB-Paket passt nicht zum H707 mit ESP32-S3 und 16 MB Flash.');
  requireThat(typeof manifest.version === 'string' && manifest.version.trim().length > 0 && manifest.version.length <= 80, 'Im Paket fehlt eine gültige Versionsangabe.');
  requireThat(manifest.images && Object.keys(manifest.images).sort().join(',') === 'app,bootloader,icu,otadata,partitions', 'Das Paket muss Bootloader, Partitionstabelle, OTA-Startdaten, Anwendung und ICU-Daten enthalten.');
  const images = {}, names = new Set();
  for (const [role, [offset, limit]] of Object.entries(IMAGE_RANGES)) {
    const image = manifest.images[role];
    requireThat(typeof image.file === 'string' && /^[a-zA-Z0-9_.-]+\.bin$/.test(image.file) && !names.has(image.file), 'Ungültiger oder mehrfach verwendeter BIN-Dateiname im Paket.');
    names.add(image.file);
    requireThat(image.offset === offset && Number.isInteger(image.size) && image.size > 0 && image.size <= limit && image.size % 4 === 0 && /^[a-f0-9]{64}$/.test(image.sha256), `Ungültige Adresse, Größe oder Prüfsumme für ${role}.`);
    const data = files.get(image.file);
    requireThat(data instanceof Uint8Array && data.length === image.size, `Datei fehlt oder Größe stimmt nicht: ${image.file}`);
    requireThat(await sha256(data) === image.sha256, `SHA-256-Prüfung fehlgeschlagen: ${image.file}`);
    images[role] = { ...image, data };
  }
  await validateImage(images.bootloader.data);
  await validateImage(images.app.data);
  validatePartitions(images.partitions.data, md5);
  requireThat(images.otadata.size === 0x2000, 'OTA-Startdaten müssen beide 4-KiB-Sektoren enthalten.');
  // A new USB installation/update deliberately boots app0, not a stale app1.
  // An erased OTA selection makes the ESP-IDF bootloader choose first valid OTA slot.
  requireThat(images.otadata.data.every(b => b === 0xff), 'Das USB-Paket muss gelöschte OTA-Startdaten für den Start von app0 enthalten.');
  return { version: manifest.version, images };
}

const GTFW_MAX_SIZE = 16 + 4096 + Object.values(IMAGE_RANGES).reduce((size, range) => size + range[1], 0);
const H707_REVISION = 'T-SIM7672G-V1.1-25-05-09';
const SEMVER = /^(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-(?:0|[1-9]\d*|[0-9A-Za-z-]*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d*|[0-9A-Za-z-]*[A-Za-z-][0-9A-Za-z-]*))*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/;

async function readGtfw(bytes, md5 = browserMd5) {
  requireThat(bytes instanceof Uint8Array && bytes.length >= 16 && bytes.length <= GTFW_MAX_SIZE, 'Ungültige GTFW-Dateigröße.');
  const header = uintView(bytes);
  requireThat(header.getUint32(0) === 0x47544657 && bytes[4] === 3 && bytes[5] === 1 && header.getUint16(6) === 0, 'Für den Werksreset wird ein vollständiges GTFW-Paket im Format 3 benötigt.');
  const manifestSize = header.getUint32(8, true);
  const appSize = header.getUint32(12, true);
  requireThat(manifestSize >= 2 && manifestSize <= 4096 && appSize > 0 && appSize <= Math.floor(IMAGE_RANGES.app[1] * 85 / 100)
    && bytes.length >= 16 + manifestSize + appSize, 'GTFW-Längenangaben stimmen nicht.');
  let manifest;
  try {
    const decoder = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true });
    manifest = JSON.parse(decoder.decode(bytes.subarray(16, 16 + manifestSize)));
  } catch {
    throw new Error('Ungültiges GTFW-Manifest.');
  }
  requireThat(manifest?.format_version === 3 && typeof manifest.firmware_version === 'string'
    && manifest.firmware_version.length <= 64 && manifest.firmware_version.trim() === manifest.firmware_version
    && SEMVER.test(manifest.firmware_version) && manifest.payload_size === appSize, 'Ungültiges GTFW-Manifest.');
  requireThat(manifest.board_target === BOARD.id && (manifest.board_revision === null || manifest.board_revision === H707_REVISION),
    'Die Firmware passt nicht zum H707.');
  const bootSize = manifest.bootloader_size, tableSize = manifest.partitions_size, icuSize = manifest.icu_size;
  requireThat(Number.isInteger(bootSize) && bootSize >= 24 && bootSize <= IMAGE_RANGES.bootloader[1] && bootSize % 4 === 0 &&
    Number.isInteger(tableSize) && tableSize >= 256 && tableSize <= IMAGE_RANGES.partitions[1] && tableSize % 4 === 0 &&
    Number.isInteger(icuSize) && icuSize > 0 && icuSize <= IMAGE_RANGES.icu[1] && icuSize % 4 === 0,
    'Ungültige Größen der Werksimages.');
  const start = 16 + manifestSize, factory = start + appSize;
  const icuStart = factory + bootSize + tableSize + IMAGE_RANGES.otadata[1];
  requireThat(bytes.length === icuStart + icuSize, 'GTFW-Längenangaben stimmen nicht.');
  const data = {
    app: bytes.subarray(start, factory),
    bootloader: bytes.subarray(factory, factory + bootSize),
    partitions: bytes.subarray(factory + bootSize, factory + bootSize + tableSize),
    otadata: bytes.subarray(factory + bootSize + tableSize, icuStart),
    icu: bytes.subarray(icuStart),
  };
  requireThat(await sha256(data.app) === manifest.payload_sha256 &&
    await sha256(bytes.subarray(factory)) === manifest.factory_sha256 &&
    await sha256(data.icu) === manifest.icu_sha256, 'GTFW-SHA-256 stimmt nicht.');
  await validateImage(data.app);
  await validateImage(data.bootloader);
  validatePartitions(data.partitions, md5);
  requireThat(data.otadata.every(byte => byte === 0xff), 'Ungültige OTA-Startdaten.');
  const images = {};
  for (const [role, [offset]] of Object.entries(IMAGE_RANGES)) images[role] = {offset, data: data[role]};
  return {version: manifest.firmware_version, images};
}

async function encodeBackup(data, info) {
  requireThat(data.length === BOARD.flashSize, 'Unvollständige Sicherung; es wird keine Sicherungsdatei erzeugt.');
  const metadata = { format: 1, board: BOARD.id, chip: info.chip, flashSize: data.length, mac: info.mac.toLowerCase(), createdAt: new Date().toISOString(), sha256: await sha256(data) };
  const header = new TextEncoder().encode(JSON.stringify(metadata));
  const bytes = new Uint8Array(BACKUP_MAGIC.length + 4 + header.length + data.length);
  bytes.set(BACKUP_MAGIC);
  uintView(bytes).setUint32(BACKUP_MAGIC.length, header.length, true);
  bytes.set(header, BACKUP_MAGIC.length + 4);
  bytes.set(data, BACKUP_MAGIC.length + 4 + header.length);
  return { bytes, metadata };
}

async function decodeBackup(bytes) {
  requireThat(bytes instanceof Uint8Array && bytes.length >= BACKUP_MAGIC.length + 4 && bytes.length <= BOARD.flashSize + 65549, 'Ungültige Größe der Sicherungsdatei.');
  requireThat(BACKUP_MAGIC.every((value, i) => bytes[i] === value), 'Keine TrackingPlatform-Sicherung (.tpbackup).');
  const length = uintView(bytes).getUint32(BACKUP_MAGIC.length, true);
  requireThat(length > 0 && length <= 65536 && bytes.length === BACKUP_MAGIC.length + 4 + length + BOARD.flashSize, 'Die Sicherung ist unvollständig oder hat zusätzliche Daten.');
  const at = BACKUP_MAGIC.length + 4;
  const metadata = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(bytes.subarray(at, at+length)));
  requireThat(metadata.format === 1 && metadata.board === BOARD.id && metadata.chip === BOARD.chip && metadata.flashSize === BOARD.flashSize && /^[a-f0-9]{2}(:[a-f0-9]{2}){5}$/.test(metadata.mac) && /^[a-f0-9]{64}$/.test(metadata.sha256), 'Die Sicherungsinformationen passen nicht zu diesem Gerätetyp.');
  const data = bytes.subarray(at+length);
  requireThat(await sha256(data) === metadata.sha256, 'Die Sicherung ist beschädigt: SHA-256 stimmt nicht überein.');
  return { metadata, data };
}

class FlasherSession {
  constructor(loader, info, md5, progress = () => {}) {
    this.loader = loader; this.info = info; this.md5 = md5; this.progress = progress;
    this.connected = true; this.busy = false;
  }
  async perform(work) {
    requireThat(this.connected && !this.busy, 'Keine freie Geräteverbindung. Bitte zuerst verbinden oder den laufenden Vorgang abwarten.');
    this.busy = true;
    try { return await work(); }
    catch (error) {
      this.connected = false;
      try { await this.loader.transport.disconnect(); } catch { /* Original error remains visible. */ }
      throw error;
    } finally { this.busy = false; }
  }
  async readVerified(offset, length, report = () => {}) {
    const data = new Uint8Array(length);
    for (let done = 0; done < length;) {
      const count = Math.min(BLOCK_SIZE, length - done);
      const block = await this.loader.readFlash(offset + done, count);
      requireThat(block.length === count, 'Unvollständiger Flash-Lesevorgang.');
      // esptool-js 0.7.1 leaves the mandatory stub READ_FLASH MD5 frame unread.
      // Consume and verify it before issuing any further command (Espressif protocol).
      const digest = await this.loader.transport.read(this.loader.FLASH_READ_TIMEOUT);
      requireThat(digest instanceof Uint8Array && digest.length === 16 && hex(digest) === this.md5(block), 'Prüfsummenfehler beim Auslesen. Die Verbindung wird beendet.');
      data.set(block, done); done += count; report(done / length);
    }
    return data;
  }
  async backup() {
    return this.perform(async () => {
      const data = await this.readVerified(0, this.info.flashSize, fraction => this.progress('Flash lesen und prüfen', fraction * 95));
      this.progress('Sicherungsdatei erstellen', 97);
      const backup = await encodeBackup(data, this.info);
      this.progress('Sicherung vollständig geprüft. Datei jetzt herunterladen.', 100);
      return backup;
    });
  }
  async install(pkg) {
    return this.perform(async () => {
      await validateImage(pkg.images.bootloader.data, this.info.revision);
      await validateImage(pkg.images.app.data, this.info.revision);
      this.progress('Internen Flash löschen und alle fünf Images schreiben', 0);
      await this.writeVerified(Object.values(pkg.images), true);
      this.progress('Alle fünf Images auf dem Gerät geprüft.', 100);
    });
  }
  async restore(backup) {
    requireThat(backup.metadata.mac === this.info.mac.toLowerCase(), 'Diese Sicherung gehört zu einem anderen Tracker (MAC-Adresse).');
    requireThat(backup.data.length === this.info.flashSize, 'Die Flashgröße der Sicherung stimmt nicht mit dem Gerät überein.');
    return this.perform(async () => {
      requireThat(await sha256(backup.data) === backup.metadata.sha256, 'Die Sicherungsdaten haben sich geändert.');
      this.progress('Flash löschen und Sicherung wiederherstellen', 0);
      await this.writeVerified([{ data: backup.data, offset: 0 }], true);
      this.progress('Sicherung zurückgeschrieben und geprüft. Tracker jetzt neu starten.', 100);
    });
  }
  async writeVerified(images, eraseAll) {
    const total = images.reduce((sum, image) => sum + image.data.length, 0);
    await this.loader.writeFlash({
      fileArray: images.map(image => ({ address: image.offset, data: image.data })),
      flashMode: 'keep', flashFreq: 'keep', flashSize: 'keep', eraseAll, compress: true,
      calculateMD5Hash: this.md5,
      reportProgress: (index, written, size) => {
        const before = images.slice(0,index).reduce((sum,image) => sum + image.data.length,0);
        this.progress('Flash schreiben; anschließend Prüfsumme vergleichen', Math.min(99, 99 * (before + images[index].data.length * written / Math.max(1,size)) / total));
      }
    });
  }
  async disconnect(restart = false) {
    requireThat(!this.busy, 'Ein Vorgang läuft noch.');
    try {
      if (restart && this.connected) {
        // esptool-js 0.7.1 releases RTS in hard_reset. Query the chip before asserting reset.
        const usbOtg = await this.loader.usesUsbOtg();
        await this.loader.transport.setRTS(true);
        await this.loader.after('hard_reset', usbOtg);
      }
    }
    finally { this.connected = false; await this.loader.transport.disconnect(); }
  }
}

async function openSession(port, log, progress, drivers) {
  const { ESPLoader, Transport } = drivers || globalThis.TrackingEspTool;
  const transport = new Transport(port, false);
  const loader = new ESPLoader({ transport, baudrate: 460800, romBaudrate: 115200, terminal: { clean() {}, write: log, writeLine: log }, debugLogging: false });
  try {
    await loader.detectChip();
    requireThat(loader.chip.CHIP_NAME === BOARD.chip, 'Falscher Chip: Dieser Flasher ist für den H707 mit ESP32-S3 vorbereitet.');
    const security = await loader.getSecurityInfo();
    const flags = security.parsedFlags;
    const encrypted = security.flashCryptCnt.toString(2).replaceAll('0','').length % 2 === 1;
    requireThat(!flags.SECURE_BOOT_EN && !flags.SECURE_DOWNLOAD_ENABLE && !encrypted, 'Secure Boot, Flash-Verschlüsselung oder geschützter Downloadmodus ist aktiv. Dieses Gerät kann mit diesem Flasher nicht bearbeitet werden. Es werden keine Schutzbits geändert.');
    const mac = await loader.chip.readMac(loader);
    // 0.7.1 inherits ESP32 getChipRevision on S3, including wrong register bases.
    // Use the target-specific eFuse readers, also for runStub's internal lookup.
    const revision = 100 * await loader.chip.getMajorChipVersion(loader) + await loader.chip.getMinorChipVersion(loader);
    requireThat(Number.isInteger(revision) && revision >= 0, 'Chiprevision konnte nicht ermittelt werden.');
    loader.chip.getChipRevision = async () => revision;
    if (loader.chip.postConnect) await loader.chip.postConnect(loader);
    await loader.runStub();
    await loader.changeBaud(); // Explicit 115200 ROM → 460800 transfer configuration above.
    const size = await loader.detectFlashSize();
    const flashSize = size ? loader.flashSizeBytes(size) : -1;
    requireThat(flashSize === BOARD.flashSize, 'Die erkannte Flashgröße ist nicht 16 MB. Bitte das Gerätemodell prüfen.');
    return new FlasherSession(loader, { chip: loader.chip.CHIP_NAME, flashSize, mac, revision }, browserMd5, progress);
  } catch (error) { try { await transport.disconnect(); } catch {} throw error; }
}

// The V2 provisioning command is sent at most once, on this selected port, after the new firmware is ready.
async function finishFactoryInstall(port, provisioning, options = {}) {
  const command = buildProvisioningCommand(provisioning);
  const timeoutMs = Number.isFinite(options.timeoutMs) ? options.timeoutMs : 120000;
  const staWaitMs = Number.isFinite(options.staWaitMs) ? options.staWaitMs : 12000;
  const onStage = typeof options.onStage === 'function' ? options.onStage : () => {};
  const hasWifi = Boolean(provisioning.wifiSsidHex);
  const reconnectUntil = Date.now() + 10000;
  for (;;) {
    try {
      await port.open({baudRate: 115200});
      break;
    } catch (error) {
      if (error.name !== 'NetworkError' || Date.now() >= reconnectUntil) throw error;
      await new Promise(resolve => setTimeout(resolve, 250));
    }
  }
  let reader, writer, timer;
  let waitingSta = false;
  const cancelIo = () => {
    reader?.cancel().catch(() => {});
    writer?.abort().catch(() => {});
  };
  try {
    reader = port.readable.getReader();
    writer = port.writable.getWriter();
    timer = setTimeout(cancelIo, timeoutMs);
    const decoder = new TextDecoder();
    let pending = '', sent = false, sdResult = '', apName = '', apIp = '', staIp = '';
    for (;;) {
      const {value, done} = await reader.read();
      if (done) {
        if (waitingSta) return { sdResult, apName, apIp, staIp };
        throw new Error('USB-Verbindung beendet oder Zeitlimit erreicht. Abschluss der Einrichtung unbestätigt.');
      }
      pending += decoder.decode(value, {stream: true});
      const lines = pending.split('\n');
      pending = lines.pop();
      requireThat(pending.length <= 4096, 'Ungültige Antwort vom Tracker.');
      for (const text of lines) {
        const line = text.replace(/\r$/, '');
        if (line === 'USB_FACTORY_READY_V2' && !sent) {
          sent = true;
          await writer.write(utf8Bytes(command));
        } else if (sent && line.startsWith('USB_FACTORY_SD_V2 ')) {
          sdResult = line.slice('USB_FACTORY_SD_V2 '.length);
          requireThat(['complete', 'sd_unavailable'].includes(sdResult),
            'Firmware geschrieben. Die SD-Karte konnte nicht formatiert und geprüft werden.');
        } else if (line.startsWith('USB_FACTORY_ERROR_V2 ')) {
          const code = line.slice('USB_FACTORY_ERROR_V2 '.length).replace(/[^a-z0-9_]/g, '');
          throw new Error('Einrichtung am Tracker abgelehnt (' + (code || 'unknown') + ').');
        } else if (line === 'CONFIG_STORAGE_INITIALIZATION_ERROR' || line === 'CONFIG_STORAGE_UNAVAILABLE') {
          throw new Error('Der Tracker konnte den internen Konfigurationsspeicher nicht initialisieren.');
        } else if (sent && ['PORTAL_START_ERROR', 'WIFI_CONFIGURATION_ERROR', 'OTA_BOOT_GUARD_ERROR'].includes(line)) {
          throw new Error('Einrichtung am Tracker fehlgeschlagen (' + line + ').');
        } else if (sent && line.startsWith('PORTAL_AP_SSID: ')) {
          const candidate = line.slice('PORTAL_AP_SSID: '.length);
          const candidateBytes = utf8Bytes(candidate);
          requireThat(candidateBytes.length >= 1 && candidateBytes.length <= 32 && !hasControlChars(candidate),
            'Ungültiger Access-Point-Name vom Tracker.');
          apName = candidate;
        } else if (sent && line.startsWith('PORTAL_ADDRESS:')) {
          for (const field of line.split(/\s+/).slice(1)) {
            if (field.startsWith('AP=')) {
              const candidate = field.slice(3);
              if (IPV4_PATTERN.test(candidate)) apIp = candidate;
            } else if (field.startsWith('STA=')) {
              const candidate = field.slice(4);
              if (IPV4_PATTERN.test(candidate)) staIp = candidate;
            }
          }
          if (waitingSta && staIp) return { sdResult, apName, apIp, staIp };
        } else if (line === 'PORTAL_READY') {
          requireThat(sent && sdResult && apName && apIp,
            'Unvollständige Einrichtungsbestätigung vom Tracker.');
          if (!hasWifi || staIp || staWaitMs <= 0) {
            return { sdResult, apName, apIp, staIp };
          }
          waitingSta = true;
          clearTimeout(timer);
          timer = setTimeout(cancelIo, staWaitMs);
          onStage('waitingSta');
        }
      }
    }
  } finally {
    clearTimeout(timer);
    reader?.releaseLock();
    writer?.releaseLock();
    await port.close();
  }
}

const UI_TEXT = Object.freeze({
  de: Object.freeze({
    pageTitle: 'TrackingPlatform · USB-Flasher',
    backToPlatform: 'Zurück zur Plattform',
    languageLabel: 'Sprache',
    heading: 'Firmware flashen',
    subtitle: 'Für H707-Tracker mit ESP32-S3 und 16 MB Flash.',
    fileTitle: 'Firmwaredatei',
    fileIdle: 'Lokale Datei im Format .gtfw auswählen.',
    browse: 'Durchsuchen',
    setupTitle: 'Ersteinrichtung',
    setupHelp: 'Administrator-PIN und eigenen AP-WLAN-Schlüssel festlegen (00000000 ist nicht erlaubt). Optional kann direkt ein lokales WLAN eingetragen werden. Die oben gewählte Sprache wird auf dem Tracker gespeichert.',
    pinLabel: 'Administrator-PIN (8–32 Ziffern)',
    pinConfirmLabel: 'Administrator-PIN wiederholen',
    apKeyLabel: 'AP-WLAN-Schlüssel (8–63 Bytes)',
    apKeyConfirmLabel: 'AP-WLAN-Schlüssel wiederholen',
    wifiSsidLabel: 'WLAN-Name (optional)',
    wifiPasswordLabel: 'WLAN-Passwort (optional)',
    showPassword: 'Passwort anzeigen',
    errorLocaleInvalid: 'Bitte eine gültige Sprache auswählen.',
    errorPinInvalid: 'Die Administrator-PIN muss aus 8–32 Ziffern bestehen.',
    errorPinMismatch: 'Die beiden Administrator-PINs stimmen nicht überein.',
    errorApKeyDefault: '00000000 ist als AP-WLAN-Schlüssel nicht erlaubt.',
    errorApKeyInvalid: 'Der AP-WLAN-Schlüssel muss 8–63 UTF-8-Bytes lang sein und darf keine Steuerzeichen enthalten.',
    errorApKeyMismatch: 'Die beiden AP-WLAN-Schlüssel stimmen nicht überein.',
    errorWifiPairRequired: 'WLAN-Name und WLAN-Passwort müssen gemeinsam angegeben werden oder beide leer bleiben.',
    errorWifiSsidInvalid: 'Der WLAN-Name muss 1–32 UTF-8-Bytes lang sein.',
    errorWifiPasswordInvalid: 'Das WLAN-Passwort muss 8–63 UTF-8-Bytes oder genau 64 Hexzeichen lang sein.',
    usbTitle: 'Auf den Tracker schreiben',
    statusScriptMissing: 'Zum Flashen müssen die lokalen JavaScript-Dateien geladen sein.',
    flashButton: 'Flash',
    readyUsb: 'Firmware wählen, Ersteinrichtung ausfüllen, Tracker per USB anschließen und Flash starten.',
    readyNoUsb: 'Dieser Browser stellt auf dieser Seite keinen USB-Zugriff (Web Serial) bereit.',
    invalidExtension: 'Bitte eine .gtfw-Datei auswählen.',
    fileTooLarge: 'Die Firmwaredatei ist zu groß.',
    verifyUnavailable: 'SHA-256-Prüfung auf dieser Seite nicht verfügbar.',
    confirmReset: 'Werksreset starten? Alle Daten im internen Flash werden gelöscht, die eingegebenen Zugangsdaten werden übertragen und eine eingelegte SD-Karte wird vollständig formatiert.',
    resetCancelled: 'Werksreset abgebrochen.',
    connecting: 'Tracker wird verbunden …',
    writing: 'Firmware wird geschrieben und geprüft …',
    verifyingSd: 'Firmware geprüft. Der Tracker startet, richtet Zugangsdaten ein und prüft die SD-Karte …',
    waitingSta: 'Tracker eingerichtet. Warte kurz auf die IP-Adresse im lokalen WLAN …',
    installed: 'Tracker mit Firmware {version} eingerichtet. {result}',
    sdComplete: 'SD-Karte formatiert und geprüft.',
    sdUnavailable: 'Keine SD-Karte erkannt. Eine später eingelegte Karte bleibt erhalten.',
    resultApSsidLabel: 'Access-Point-SSID',
    resultApUrlLabel: 'Portal über Access Point',
    resultStaUrlLabel: 'Portal im lokalen WLAN',
    resultStaPending: 'Noch keine WLAN-IP-Adresse empfangen. Der Tracker verbindet sich im Hintergrund weiter oder ist über den Access Point erreichbar.',
    usbCancelled: 'USB-Auswahl abgebrochen.',
    usbDenied: 'Der Browser hat den USB-Zugriff für diese Seite nicht freigegeben.',
  }),
  en: Object.freeze({
    pageTitle: 'TrackingPlatform · USB Flasher',
    backToPlatform: 'Back to platform',
    languageLabel: 'Language',
    heading: 'Flash firmware',
    subtitle: 'For H707 trackers with ESP32-S3 and 16 MB flash.',
    fileTitle: 'Firmware file',
    fileIdle: 'Select a local .gtfw file.',
    browse: 'Browse',
    setupTitle: 'Initial setup',
    setupHelp: 'Set the administrator PIN and your own access-point Wi-Fi key (00000000 is not allowed). Optionally add a local Wi-Fi network. The language selected above is saved on the tracker.',
    pinLabel: 'Administrator PIN (8–32 digits)',
    pinConfirmLabel: 'Repeat administrator PIN',
    apKeyLabel: 'Access-point Wi-Fi key (8–63 bytes)',
    apKeyConfirmLabel: 'Repeat access-point Wi-Fi key',
    wifiSsidLabel: 'Wi-Fi name (optional)',
    wifiPasswordLabel: 'Wi-Fi password (optional)',
    showPassword: 'Show password',
    errorLocaleInvalid: 'Please select a valid language.',
    errorPinInvalid: 'The administrator PIN must contain 8–32 digits.',
    errorPinMismatch: 'The two administrator PINs do not match.',
    errorApKeyDefault: '00000000 is not allowed as the access-point Wi-Fi key.',
    errorApKeyInvalid: 'The access-point Wi-Fi key must be 8–63 UTF-8 bytes long without control characters.',
    errorApKeyMismatch: 'The two access-point Wi-Fi keys do not match.',
    errorWifiPairRequired: 'Enter both the Wi-Fi name and password, or leave both empty.',
    errorWifiSsidInvalid: 'The Wi-Fi name must be 1–32 UTF-8 bytes long.',
    errorWifiPasswordInvalid: 'The Wi-Fi password must be 8–63 UTF-8 bytes or exactly 64 hexadecimal characters.',
    usbTitle: 'Write to tracker',
    statusScriptMissing: 'Local JavaScript files must be loaded to flash.',
    flashButton: 'Flash',
    readyUsb: 'Select firmware, complete initial setup, connect the tracker via USB, and click Flash.',
    readyNoUsb: 'This browser does not provide USB access (Web Serial) on this page.',
    invalidExtension: 'Please select a .gtfw file.',
    fileTooLarge: 'The firmware file is too large.',
    verifyUnavailable: 'SHA-256 verification is unavailable on this page.',
    confirmReset: 'Start factory reset? All data in internal flash will be erased, your setup credentials will be provisioned, and any inserted SD card will be fully formatted.',
    resetCancelled: 'Factory reset cancelled.',
    connecting: 'Connecting to tracker …',
    writing: 'Writing and verifying firmware …',
    verifyingSd: 'Firmware verified. The tracker is rebooting, applying setup, and checking the SD card …',
    waitingSta: 'Tracker provisioned. Waiting briefly for the local Wi-Fi IP address …',
    installed: 'Tracker provisioned with firmware {version}. {result}',
    sdComplete: 'SD card formatted and verified.',
    sdUnavailable: 'No SD card detected. A card inserted later will be preserved.',
    resultApSsidLabel: 'Access-point SSID',
    resultApUrlLabel: 'Access-point portal',
    resultStaUrlLabel: 'Local Wi-Fi portal',
    resultStaPending: 'No local Wi-Fi IP address received yet. The tracker continues connecting in the background or can be reached via its access point.',
    usbCancelled: 'USB port selection cancelled.',
    usbDenied: 'The browser did not allow USB access for this page.',
  }),
});

function detectLanguage() {
  try {
    const query = new URLSearchParams(globalThis.location?.search || '').get('lang');
    if (query === 'de' || query === 'en') return query;
  } catch { /* Ignore invalid location search strings. */ }
  try {
    const stored = globalThis.localStorage?.getItem('tracking_flasher_locale');
    if (stored === 'de' || stored === 'en') return stored;
  } catch { /* Storage may be unavailable under file://. */ }
  const cookieMatch = String(document?.cookie || '').match(/(?:^|;\s*)tracking_locale=(de|en)(?:;|$)/);
  if (cookieMatch) return cookieMatch[1];
  const candidates = Array.isArray(navigator?.languages) && navigator.languages.length
    ? navigator.languages
    : navigator?.language ? [navigator.language] : [];
  for (const entry of candidates) {
    if (typeof entry !== 'string') continue;
    const primary = entry.trim().toLowerCase().split(/[-_]/)[0];
    if (primary === 'de' || primary === 'en') return primary;
  }
  return 'en';
}

function shouldShowBackLink(locationObject) {
  const protocol = locationObject?.protocol;
  const pathname = String(locationObject?.pathname || '');
  return (protocol === 'http:' || protocol === 'https:') && pathname.includes('/assets/flasher/');
}

function init() {
  const byId = id => document.getElementById(id);
  const fileInput = byId('firmware-file');
  const flash = byId('flash');
  const fileInfo = byId('file-info');
  const status = byId('status');
  const languageSelect = byId('language');
  const backLink = byId('back-link');
  const setupForm = byId('setup-form');
  const setupError = byId('setup-error');
  const installResultBox = byId('install-result');
  const resultApSsid = byId('result-ap-ssid');
  const resultApUrl = byId('result-ap-url');
  const resultStaRow = byId('result-sta-row');
  const resultStaUrl = byId('result-sta-url');
  const resultStaNote = byId('result-sta-note');
  const setupInputs = {
    pin: byId('setup-pin'),
    confirm_pin: byId('setup-pin-confirm'),
    ap_key: byId('setup-ap-key'),
    confirm_ap_key: byId('setup-ap-key-confirm'),
    wifi_ssid: byId('setup-wifi-ssid'),
    wifi_password: byId('setup-wifi-password'),
  };
  const passwordToggles = typeof document.querySelectorAll === 'function'
    ? [...document.querySelectorAll('.password-toggle')]
    : [];
  const usbAvailable = typeof navigator.serial?.requestPort === 'function';
  const canVerify = typeof globalThis.crypto?.subtle?.digest === 'function';
  let language = languageSelect ? detectLanguage() : 'en';
  let fileState = 'idle';
  let statusState = 'ready';
  let setupErrorKey = '';
  let lastResult = null;
  let lastVersion = '';
  let lastWifiConfigured = false;
  let firmware = null;
  const t = key => UI_TEXT[language][key];
  const readyMessage = () => t(usbAvailable ? 'readyUsb' : 'readyNoUsb');

  function clearSecrets() {
    for (const key of ['pin', 'confirm_pin', 'ap_key', 'confirm_ap_key', 'wifi_ssid', 'wifi_password']) {
      if (setupInputs[key]) setupInputs[key].value = '';
    }
    setupForm?.reset?.();
    for (const toggle of passwordToggles) {
      toggle.checked = false;
      const targetId = toggle.dataset?.target ?? toggle.getAttribute?.('data-target');
      const target = targetId ? byId(targetId) : null;
      if (target) target.type = 'password';
    }
  }

  function setControlsDisabled(disabled) {
    fileInput.disabled = disabled;
    if (languageSelect) languageSelect.disabled = disabled;
    for (const input of Object.values(setupInputs)) {
      if (input) input.disabled = disabled;
    }
    for (const toggle of passwordToggles) toggle.disabled = disabled;
  }

  function renderResult() {
    if (!installResultBox) return;
    if (!lastResult) {
      installResultBox.hidden = true;
      return;
    }
    installResultBox.hidden = false;
    if (resultApSsid) resultApSsid.textContent = lastResult.apName;
    if (resultApUrl) resultApUrl.textContent = 'http://' + lastResult.apIp;
    if (lastResult.staIp) {
      if (resultStaRow) resultStaRow.hidden = false;
      if (resultStaUrl) resultStaUrl.textContent = 'http://' + lastResult.staIp;
      if (resultStaNote) resultStaNote.hidden = true;
    } else if (lastWifiConfigured) {
      if (resultStaRow) resultStaRow.hidden = true;
      if (resultStaNote) {
        resultStaNote.hidden = false;
        resultStaNote.textContent = t('resultStaPending');
      }
    } else {
      if (resultStaRow) resultStaRow.hidden = true;
      if (resultStaNote) resultStaNote.hidden = true;
    }
  }

  function renderStatusInstalled() {
    const sdText = lastResult?.sdResult === 'complete' ? t('sdComplete') : t('sdUnavailable');
    status.textContent = t('installed').replace('{version}', lastVersion).replace('{result}', sdText);
  }

  function applyLanguage() {
    if (document.documentElement) document.documentElement.lang = language;
    if ('title' in document) document.title = t('pageTitle');
    if (languageSelect) {
      languageSelect.value = language;
      languageSelect.setAttribute?.('aria-label', t('languageLabel'));
    }
    if (typeof document.querySelectorAll === 'function') {
      for (const node of document.querySelectorAll('[data-i18n]')) {
        const key = node.dataset?.i18n ?? node.getAttribute?.('data-i18n');
        if (key && UI_TEXT[language][key]) node.textContent = UI_TEXT[language][key];
      }
      for (const node of document.querySelectorAll('[data-i18n-aria]')) {
        const key = node.dataset?.i18nAria ?? node.getAttribute?.('data-i18n-aria');
        if (key && UI_TEXT[language][key]) {
          node.setAttribute?.('aria-label', UI_TEXT[language][key]);
          node.title = UI_TEXT[language][key];
        }
      }
    }
    fileInput.setAttribute?.('aria-label', t('browse'));
    if (fileState === 'idle') fileInfo.textContent = t('fileIdle');
    if (statusState === 'ready') status.textContent = readyMessage();
    else if (statusState === 'installed' && lastResult) renderStatusInstalled();
    if (setupError) {
      setupError.hidden = !setupErrorKey;
      setupError.textContent = setupErrorKey ? t(setupErrorKey) : '';
    }
    renderResult();
  }

  for (const toggle of passwordToggles) {
    toggle.addEventListener('change', () => {
      const targetId = toggle.dataset?.target ?? toggle.getAttribute?.('data-target');
      const target = targetId ? byId(targetId) : null;
      if (target) target.type = toggle.checked ? 'text' : 'password';
    });
  }
  for (const input of Object.values(setupInputs)) {
    input?.addEventListener?.('input', () => {
      if (setupErrorKey) {
        setupErrorKey = '';
        if (setupError) {
          setupError.hidden = true;
          setupError.textContent = '';
        }
      }
    });
  }
  setupForm?.addEventListener?.('submit', event => event.preventDefault());
  globalThis.addEventListener?.('pagehide', clearSecrets);

  if (backLink) backLink.hidden = !shouldShowBackLink(globalThis.location);
  if (languageSelect) {
    languageSelect.addEventListener('change', () => {
      language = languageSelect.value === 'de' ? 'de' : 'en';
      try { globalThis.localStorage?.setItem('tracking_flasher_locale', language); } catch { /* Optional preference. */ }
      applyLanguage();
    });
  }
  applyLanguage();

  async function selectFile() {
    firmware = null;
    flash.disabled = true;
    statusState = 'ready';
    status.textContent = readyMessage();
    lastResult = null;
    renderResult();
    const file = fileInput.files[0];
    fileState = file ? 'selected' : 'idle';
    fileInfo.textContent = file ? file.name : t('fileIdle');
    if (!file) return;
    fileInput.disabled = true;
    try {
      requireThat(/\.gtfw$/i.test(file.name), t('invalidExtension'));
      requireThat(file.size <= GTFW_MAX_SIZE, t('fileTooLarge'));
      requireThat(canVerify, file.name + ' · ' + t('verifyUnavailable'));
      firmware = await readGtfw(new Uint8Array(await file.arrayBuffer()));
      fileInfo.textContent = file.name + ' · ' + firmware.version;
      flash.disabled = !usbAvailable;
    } catch (error) {
      fileState = 'error';
      fileInfo.textContent = error.message;
    } finally {
      fileInput.value = '';
      fileInput.disabled = false;
    }
  }
  fileInput.addEventListener('change', selectFile);
  if (fileInput.files.length) selectFile();

  flash.addEventListener('click', async () => {
    if (!firmware || flash.disabled) return;
    const validation = validateProvisioningInput({
      pin: setupInputs.pin?.value,
      confirmPin: setupInputs.confirm_pin?.value,
      apKey: setupInputs.ap_key?.value,
      confirmApKey: setupInputs.confirm_ap_key?.value,
      wifiSsid: setupInputs.wifi_ssid?.value,
      wifiPassword: setupInputs.wifi_password?.value,
    }, language);
    if (!validation.ok) {
      setupErrorKey = validation.errorKey;
      if (setupError) {
        setupError.hidden = false;
        setupError.textContent = t(setupErrorKey);
      }
      setupInputs[validation.field]?.focus?.();
      return;
    }
    setupErrorKey = '';
    if (setupError) {
      setupError.hidden = true;
      setupError.textContent = '';
    }
    lastResult = null;
    lastWifiConfigured = Boolean(validation.payload.wifiSsidHex);
    renderResult();
    flash.disabled = true;
    setControlsDisabled(true);
    statusState = 'custom';
    try {
      const port = await navigator.serial.requestPort();
      if (!globalThis.confirm(t('confirmReset'))) {
        status.textContent = t('resetCancelled');
        return;
      }
      status.textContent = t('connecting');
      const session = await openSession(port, () => {}, () => {});
      status.textContent = t('writing');
      await session.install(firmware);
      await session.disconnect(true);
      status.textContent = t('verifyingSd');
      lastResult = await finishFactoryInstall(port, validation.payload, {
        onStage: stage => {
          if (stage === 'waitingSta') status.textContent = t('waitingSta');
        },
      });
      lastVersion = firmware.version;
      statusState = 'installed';
      clearSecrets();
      renderStatusInstalled();
      renderResult();
    } catch (error) {
      if (error.name === 'NotFoundError') status.textContent = t('usbCancelled');
      else if (error.name === 'SecurityError' || error.name === 'NotAllowedError') status.textContent = t('usbDenied');
      else status.textContent = error.message;
    } finally {
      flash.disabled = false;
      setControlsDisabled(false);
    }
  });
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = {
    BOARD, UI_TEXT, sha256, hexFromText, validateImage, validatePartitions, validatePackage, readGtfw,
    detectLanguage, validateProvisioningInput, buildProvisioningCommand, finishFactoryInstall,
    encodeBackup, decodeBackup, FlasherSession, openSession,
  };
} else {
  init();
}
