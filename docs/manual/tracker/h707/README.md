# LILYGO T-SIM7670G-S3 (H707, V1.1)

**English** · [Deutsch](README.de.md)

Quick guide for initial installation, local portal, operation, and factory reset of the **[LILYGO T-SIM7670G-S3 (H707, V1.1)](https://www.lilygo.cc/products/t-sim-7670g-s3)** tracker.

## Requirements

- LILYGO T-SIM7670G-S3 (H707, V1.1 — PCB revision `T-SIM7672G V1.1`, not the `H802` Standard series) with GNSS antenna (plus LTE antenna and SIM card for cellular operation)
- Inserted microSD card
- USB data cable and matching `.gtfw` file from the tracker releases

## Initial Installation & Setup

1. Attach antennas and insert the SD card (and optionally the SIM card).
2. Flash firmware and initial setup (language, admin PIN, custom AP password, optional local Wi-Fi) using the [Browser / USB Flasher](../../flasher/README.md).
3. Open the local device portal: via your local Wi-Fi (DHCP hostname `esp32s3-XXXXXX`) or the tracker's access point `Tracking-H707-xxxxxx` at `http://192.168.4.1`.
4. Sign in with the admin PIN, enter the backend URL, copy/save the device token (`dvt_...`), and optionally configure SIM/APN and preferred transport (`SIM` default or `Wi-Fi`).
5. Create a device in the [backend](../../backend/README.md) and enter the device token.
6. **Initial calibration outdoors:** After initial installation or a factory reset, take the tracker outdoors with clear sky view until **10 good GNSS positions** have been received (usually a few seconds once a fix is acquired). Until then, indoor drift is suppressed and no regular positions are uploaded while the reception learning history is already being populated. Progress is shown in the local portal under **Initial calibration** (manual contact via 5× BOOT still works indoors).

## BOOT Button & Operation

- **1× short press:** Opens the local portal / AP window for 5 minutes.
- **5× short presses within 5 s:** Triggers an immediate manual backend contact.
- **Sleep & buffer:** 5 minutes after the last portal interaction, the AP closes automatically; when stationary, the tracker enters sleep. While offline, positions are buffered on the SD card.

## Updates & Factory Reset

- **Firmware updates:** Regular updates are installed via **OTA** through the local portal or the backend.
- **Factory reset on device:** Hold the BOOT button for at least **10 s** → release → within **5 s** hold again for at least **2 s** and release. Erases configuration, NVS, coredump, and modem APN, and formats the inserted SD card (firmware remains installed). Initial setup is then available again via `Tracking-H707-xxxxxx` (default password `00000000`, `http://192.168.4.1`).

## Enclosure (CAD)

The matching 3D enclosure drawing for the LILYGO T-SIM7670G-S3 (H707, V1.1) is available in [SolidCraft](https://solidcraft.io) format (`.sc`) in the repository:

- [H707-Gehaeuse-P01.sc](../../../../hardware/cad/H707-Gehaeuse-P01.sc)

## Screenshots

### Overview & Connection

![Overview & Connection](01-portal-overview-connection.png)

### Device status

![Device status](02-portal-device-status.png)

### Diagnostic log

![Diagnostic log](03-portal-diagnostic-log.png)

### Restarts and monitoring

![Restarts and monitoring](04-portal-restarts-monitoring.png)

### Backend and recording

![Backend and recording](05-portal-backend-recording.png)

### Stored Wi-Fi network

![Stored Wi-Fi network](06-portal-wifi.png)

### Own access point

![Own access point](07-portal-access-point.png)

### SIM and cellular

![SIM and cellular](08-portal-sim-cellular.png)

### Update carrier data

![Update carrier data](09-portal-carrier-data.png)

### Install firmware

![Install firmware](10-portal-firmware.png)

### Device token

![Device token](11-portal-device-token.png)

### Change administrator PIN

![Change administrator PIN](12-portal-change-pin.png)

### Factory reset on the device

![Factory reset on the device](13-portal-factory-reset.png)
