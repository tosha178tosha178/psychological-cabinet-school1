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

  const png = await sharp(source, { density: 384 })
    .resize(512, 512, { fit: "contain" })
    .png()
    .toBuffer();

  fs.writeFileSync(pngPath, png);
  const ico = await pngToIco(png);
  fs.writeFileSync(icoPath, ico);
  console.log("Созданы assets/app-icon.png и assets/app-icon.ico");
}

main().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
