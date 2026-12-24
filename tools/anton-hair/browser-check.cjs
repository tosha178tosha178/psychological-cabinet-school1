const {chromium,devices}=require('playwright');
const fs=require('node:fs');
const assert=require('node:assert/strict');
const URL='https://psysbor1.ru/psyspace/anton-smyslov.html?check=hair-20261224';
(async()=>{
 const browser=await chromium.launch({
   ...(fs.existsSync('/usr/bin/google-chrome')?{executablePath:'/usr/bin/google-chrome'}:{}),
   headless:true,args:['--no-sandbox','--disable-dev-shm-usage','--use-gl=angle','--use-angle=swiftshader','--enable-unsafe-swiftshader']
 });
 try{
   fs.mkdirSync('screenshots',{recursive:true});
   const desktop=await browser.newPage({viewport:{width:1180,height:1000},deviceScaleFactor:1});
   async function load(page,variant){
     page.on('pageerror',err=>console.error('PAGE ERROR:',err.message));
     const r=page.waitForResponse(r=>r.url().includes('/'+variant+'?v=hair-20261224'),{timeout:300000});
     await page.goto(URL,{waitUntil:'domcontentloaded',timeout:60000});
     assert.equal((await r).status(),200);
     await page.waitForFunction(()=>document.querySelector('#live-status')?.textContent?.includes('Поверните Антона'),{},{timeout:300000});
     const canvas=page.locator('#live canvas');assert.equal(await canvas.count(),1);
     assert(await page.locator('#expression').isDisabled());
     assert(await page.locator('#film-play').isDisabled());
     console.log('PASS model loaded:',variant);
     return canvas;
   }
   const canvas=await load(desktop,'anton-8k-hair-polished.glb');
   await canvas.screenshot({path:'screenshots/01-desktop-whole.png',timeout:90000});
   await desktop.locator('#face').click();
   await canvas.screenshot({path:'screenshots/02-desktop-face.png',timeout:90000});
   const b=await canvas.boundingBox();await desktop.mouse.move(b.x+b.width*.5,b.y+b.height*.5);await desktop.mouse.down();await desktop.mouse.move(b.x+b.width*.7,b.y+b.height*.51,{steps:4});await desktop.mouse.up();
   await canvas.screenshot({path:'screenshots/03-desktop-rotated.png',timeout:90000});
   assert(!fs.readFileSync('screenshots/02-desktop-face.png').equals(fs.readFileSync('screenshots/03-desktop-rotated.png')),'Portrait did not rotate');
   await desktop.locator('#free-mode').click();await canvas.screenshot({path:'screenshots/04-room.png',timeout:90000});await desktop.close();
   const mobile=await browser.newPage({...devices['Pixel 7'],viewport:{width:390,height:844},deviceScaleFactor:1});
   const mc=await load(mobile,'anton-hair-mobile.glb');
   await mc.screenshot({path:'screenshots/05-mobile-whole.png',timeout:90000});
   await mobile.locator('#face').click();await mc.screenshot({path:'screenshots/06-mobile-face.png',timeout:90000});
   console.log('PASS: desktop and Android mobile variants, face, full body, orbit, room, animation guards.');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exit(1)});
