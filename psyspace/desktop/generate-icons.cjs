const fs = require("node:fs");
const path = require("node:path");
const sharp = require("sharp");
const pngToIco = require("png-to-ico");

async function renderPng(source, size) {
  return sharp(source, { density: 512 })
    .resize(size, size, {
      fit: "contain",
      background: { r: 255, g: 255, b: 255, alpha: 0 }
    })
    .png({ compressionLevel: 9 })
    .toBuffer();
}

async function main() {
  const assetsDir = path.join(__dirname, "assets");
  fs.mkdirSync(assetsDir, { recursive: true });

  const source = path.join(__dirname, "..", "favicon.svg");
  const pngPath = path.join(assetsDir, "app-icon.png");
  const icoPath = path.join(assetsDir, "app-icon.ico");

  if (!fs.existsSync(source)) {
    throw new Error("Не найден фирменный файл psyspace/favicon.svg");
  }

  // Стандартные размеры Windows ICO: отдельные изображения для Explorer,
  // меню «Пуск», панели задач и высокоплотных экранов.
  const sizes = [16, 32, 48, 64, 128, 256];
  const images = [];

  for (const size of sizes) {
    images.push(await renderPng(source, size));
  }

  const preview = await renderPng(source, 512);
  const ico = await pngToIco(images);

  // Не допускаем сборку с пустым или повреждённым ICO.
  if (
    ico.length < 22 ||
    ico.readUInt16LE(0) !== 0 ||
    ico.readUInt16LE(2) !== 1 ||
    ico.readUInt16LE(4) !== sizes.length
  ) {
    throw new Error("Сформирован некорректный ICO-файл PsySpace");
  }

  fs.writeFileSync(pngPath, preview);
  fs.writeFileSync(icoPath, ico);

  console.log(
    `Иконки PsySpace готовы: app-icon.ico (${sizes.join(", ")} px), app-icon.png (512 px)`
  );
}

main().catch((error) => {
  console.error("[PsySpace icons] Ошибка генерации:", error);
  process.exitCode = 1;
});
