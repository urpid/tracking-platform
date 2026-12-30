# Browser / USB Flasher

**English** · [Deutsch](README.de.md)

Browser tool for initial USB flashing and full resets of a **[LILYGO T-SIM7670G-S3 (H707, V1.1)](https://www.lilygo.cc/products/t-sim-7670g-s3)** tracker including direct initial setup (V2 protocol).

## Requirements

- Chromium-based browser with **Web Serial** support
- USB data cable for the LILYGO T-SIM7670G-S3 (H707)
- `.gtfw` file from the tracker releases
- Inserted microSD card in the tracker (formatted during installation)

## Open the Flasher

- From an installed backend: click **USB Flasher** in the header (`assets/flasher/`, opens in a new tab).
- Locally from the repository: open `code/flasher/source/index.html` in your browser.

## Initial Installation via USB

1. Select the matching **`.gtfw` file** in the flasher.
2. Fill in **Initial setup**: choose language at the top (default: English with browser detection), admin PIN (8–32 digits), custom AP password (8–63 bytes, not `00000000`), and optionally a local Wi-Fi network (SSID + password).
3. Connect the LILYGO T-SIM7670G-S3 (H707) via USB, click **Flash**, select the serial port, and confirm the erase prompt.
4. Do not interrupt until completion is reported. The flasher writes bootloader, partitions, firmware, and ICU data, sends the initial setup via V2, formats the inserted SD card, and displays the AP SSID and portal address(es).

## Important Notes

- USB flashing erases the entire internal flash and formats the inserted SD card.
- All entered credentials are cleared after completion and when leaving the page.
- Regular firmware updates are installed via **OTA** through the device portal or backend — not via USB. Continue with [LILYGO T-SIM7670G-S3 (H707, V1.1)](../tracker/h707/README.md).

## Screenshots

![Browser / USB Flasher](screenshot.png)
