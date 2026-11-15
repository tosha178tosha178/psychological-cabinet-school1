const fs = require("node:fs");
const path = require("node:path");
const sharp = require("sharp");
const pngToIco = require("png-to-ico");

async function main() {
  const assetsDir = path.join(__dirname, "assets");
  fs.mkdirSync(assetsDir, { recursive: true });
  const source = path.join(__dirname, "..", "favicon.svg");
  const pngPath = path.join(assetsDir, "app-icon.png");
  const icoPath = path.join(assetsDir, "app-icon.ico");

  if (!fs.existsSync(source)) {
    throw new Error("Не найден фирменный файл psyspace/favicon.svg");
  }

  // Windows taskbar and Explorer may request different icon sizes.
  // Embed a complete set instead of relying on a single 512px image.
  const sizes = [16, 24, 32, 48, 64, 128, 256];
  const iconBuffers = [];
  for (const size of sizes) {
    const buffer = await sharp(source, { density: 384 })
      .resize(size, size, { fit: "contain", background: { r: 255, g: 255, b: 255, alpha: 0 } })
      .png()
      .toBuffer();
    iconBuffers.push(buffer);
  }

  const preview = await sharp(source, { density: 384 })
    .resize(512, 512, { fit: "contain", background: { r: 255, g: 255, b: 255, alpha: 0 } })
    .png()
    .toBuffer();

  fs.writeFileSync(pngPath, preview);
  fs.writeFileSync(icoPath, await pngToIco(iconBuffers));
  console.log("Созданы многоразмерные assets/app-icon.ico и assets/app-icon.png");
}

main().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
