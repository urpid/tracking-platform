import { copyFile, cp, mkdir, readdir, readFile, writeFile } from "node:fs/promises";
import { fileURLToPath } from "node:url";

const binaryExtensions = /\.(?:png|jpe?g|gif|webp|ico|woff2?|ttf|eot|otf)$/i;

async function normalizeLineEndings(directory) {
  for (const entry of await readdir(directory, { withFileTypes: true })) {
    const entryPath = `${directory}/${entry.name}`;
    if (entry.isDirectory()) {
      await normalizeLineEndings(entryPath);
      continue;
    }
    if (!entry.isFile() || binaryExtensions.test(entry.name)) {
      continue;
    }
    const bytes = await readFile(entryPath);
    if (bytes.includes(0) || !bytes.includes("\r\n")) {
      continue;
    }
    const normalized = Buffer.from(
      bytes.toString("latin1").replaceAll("\r\n", "\n"),
      "latin1",
    );
    await writeFile(entryPath, normalized);
  }
}

const root = fileURLToPath(new URL("../../", import.meta.url));
const destination = `${root}source/assets/vendor`;
await mkdir(`${destination}/jquery`, { recursive: true });
await copyFile(
  `${root}node_modules/jquery/dist/jquery.min.js`,
  `${destination}/jquery/jquery.min.js`,
);
await copyFile(
  `${root}node_modules/jquery/LICENSE.txt`,
  `${destination}/jquery/LICENSE.txt`,
);
await cp(`${root}node_modules/leaflet/dist`, `${destination}/leaflet`, {
  recursive: true,
});
await copyFile(
  `${root}node_modules/leaflet/LICENSE`,
  `${destination}/leaflet/LICENSE`,
);
await normalizeLineEndings(destination);
process.stdout.write(
  "Local jQuery and Leaflet assets copied to source/assets/vendor/ (LF normalized).\n",
);
