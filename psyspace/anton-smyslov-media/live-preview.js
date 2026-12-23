import * as T from 'https://cdn.jsdelivr.net/npm/three@0.170.0/build/three.module.js';
const host=document.getElementById('live'),caption=document.getElementById('live-caption'),seek=document.getElementById('seek'),play=document.getElementById('play');
try{
const renderer=new T.WebGLRenderer({antialias:true});renderer.setPixelRatio(Math.min(devicePixelRatio,2));renderer.setClearColor(0x173c30);renderer.toneMapping=T.ACESFilmicToneMapping;renderer.toneMappingExposure=1.02;renderer.shadowMap.enabled=true;renderer.shadowMap.type=T.PCFSoftShadowMap;host.prepend(renderer.domElement);
const scene=new T.Scene(),camera=new T.PerspectiveCamera(36,9/16,.1,100);
const textures=new Map();
function surface(kind){if(textures.has(kind))return textures.get(kind);const c=document.createElement('canvas');c.width=c.height=256;const ctx=c.getContext('2d');let seed=42;const rand=()=>{seed=(seed*1664525+1013904223)>>>0;return seed/4294967296};ctx.fillStyle='#dedede';ctx.fillRect(0,0,256,256);if(kind==='wood'){for(let i=0;i<180;i++){ctx.strokeStyle='rgba(65,40,22,'+(.025+rand()*.10)+')';ctx.beginPath();const y=rand()*256;ctx.moveTo(0,y);ctx.bezierCurveTo(85,y+rand()*12,170,y-rand()*12,256,y);ctx.stroke()}}else{for(let i=0;i<18000;i++){ctx.fillStyle=rand()>.5?'rgba(255,255,255,.12)':'rgba(0,0,0,.09)';ctx.fillRect(rand()*256,rand()*256,1,1)}}const tex=new T.CanvasTexture(c);tex.colorSpace=T.SRGBColorSpace;tex.wrapS=tex.wrapT=T.RepeatWrapping;tex.anisotropy=Math.min(8,renderer.capabilities.getMaxAnisotropy());textures.set(kind,tex);return tex}
function mesh(parent,geo,color,x,y,z){const m=new T.Mesh(geo,new T.MeshStandardMaterial({color,roughness:.72,metalness:0}));m.position.set(x,y,z);parent.add(m);return m}
function roundedBox(w,h,d,r){const g=new T.BoxGeometry(w,h,d,6,6,6),a=g.attributes.position;const hx=w/2-r,hy=h/2-r,hz=d/2-r;for(let i=0;i<a.count;i++){const x=a.getX(i),y=a.getY(i),z=a.getZ(i),cx=Math.max(-hx,Math.min(hx,x)),cy=Math.max(-hy,Math.min(hy,y)),cz=Math.max(-hz,Math.min(hz,z)),v=new T.Vector3(x-cx,y-cy,z-cz).normalize().multiplyScalar(r);a.setXYZ(i,cx+v.x,cy+v.y,cz+v.z)}g.computeVertexNormals();return g}
const box=(p,w,h,d,c,x,y,z)=>mesh(p,(w<3&&h<3&&d<3&&Math.min(w,h,d)>.045&&[0x775039,0x49392f,0xb58a61].includes(c))?roundedBox(w,h,d,Math.min(.035,w/4,h/4,d/4)):new T.BoxGeometry(w,h,d),c,x,y,z),sphere=(p,r,c,x,y,z)=>mesh(p,new T.SphereGeometry(r,32,24),c,x,y,z);
const wood=0x775039,cream=0xd9cbb5,brass=0xc4a36a;
const floor=box(scene,8,.12,8,0xcba77d,0,-.06,0);
const fc=document.createElement('canvas');fc.width=fc.height=1024;const fx=fc.getContext('2d');let fs=912;const fr=()=>{fs=(fs*1664525+1013904223)>>>0;return fs/4294967296};
for(let row=0;row<32;row++){const y=row*32;for(let x=-((row%3)*137);x<1024;x+=410){const v=Math.floor(fr()*19);fx.fillStyle='rgb('+(199+v)+','+(163+v)+','+(119+v)+')';fx.fillRect(x,y,409,31);fx.save();fx.beginPath();fx.rect(x,y,409,31);fx.clip();for(let j=0;j<35;j++){const yy=y+fr()*31;fx.strokeStyle='rgba(104,65,35,'+(.025+fr()*.10)+')';fx.beginPath();fx.moveTo(x,yy);fx.bezierCurveTo(x+140,yy+fr()*4,x+270,yy-fr()*4,x+410,yy);fx.stroke()}fx.restore();fx.fillStyle='rgba(91,63,38,.22)';fx.fillRect(x,y,1,32);fx.fillRect(x,y+31,410,1)}}
const ft=new T.CanvasTexture(fc);ft.colorSpace=T.SRGBColorSpace;ft.anisotropy=Math.min(8,renderer.capabilities.getMaxAnisotropy());floor.material.color.setHex(0xffffff);floor.material.map=ft;floor.material.roughness=.66;

box(scene,8,3.8,.16,0x254d40,0,1.9,-3.5);box(scene,.16,3.8,8,0xe2d8c6,-4,1.9,0);
for(let x=-3.8;x<4;x+=.16)box(scene,.045,1.15,.06,wood,x,.58,-3.38);box(scene,8,.07,.12,brass,0,1.18,-3.36);
const desk=new T.Group();desk.position.set(-1.25,0,-.75);scene.add(desk);box(desk,2.1,.12,.95,wood,0,.79,0);for(const x of [-.85,.85])box(desk,.12,.75,.75,0x49392f,x,.38,0);
box(desk,.58,.035,.4,0x333333,.25,.88,0);box(desk,.58,.38,.035,0x263e35,.25,1.07,-.19);box(desk,.48,.28,.008,0x7db6a0,.25,1.07,-.164);for(let i=0;i<3;i++)box(desk,.12,.045,.009,0xe5eee6,.12+i*.14,1.09,-.157);
for(let i=0;i<4;i++)box(desk,.29,.025,.22,0xf3e9d8,-.55,.88+i*.025,.1);
mesh(desk,new T.CylinderGeometry(.13,.13,.025,32),brass,.75,.87,-.25);mesh(desk,new T.CylinderGeometry(.018,.018,.43,16),brass,.75,1.08,-.25);mesh(desk,new T.ConeGeometry(.16,.18,32),0xeee0c2,.75,1.34,-.25);
function cushion(p,w,h,d,c,x,y,z){const g=new T.SphereGeometry(1,40,28),a=g.attributes.position;const shape=v=>Math.sign(v)*Math.pow(Math.abs(v),.64);for(let i=0;i<a.count;i++)a.setXYZ(i,shape(a.getX(i))*w/2,shape(a.getY(i))*h/2,shape(a.getZ(i))*d/2);g.computeVertexNormals();return mesh(p,g,c,x,y,z)}
function piping(p,w,d,y,c){const points=[];for(let i=0;i<=64;i++){const a=i/64*Math.PI*2;points.push(new T.Vector3(Math.sign(Math.cos(a))*Math.pow(Math.abs(Math.cos(a)),.64)*w/2,y,Math.sign(Math.sin(a))*Math.pow(Math.abs(Math.sin(a)),.64)*d/2))}mesh(p,new T.TubeGeometry(new T.CatmullRomCurve3(points.slice(0,-1),true),64,.008,5,true),c,0,0,0)}
function chair(x,z,rot,c){const p=new T.Group();p.position.set(x,0,z);p.rotation.y=rot;scene.add(p);cushion(p,.85,.3,.85,c,0,.43,0);piping(p,.82,.82,.43,c===cream?0xb7a58d:0x708779);cushion(p,.85,.85,.28,c,0,.82,-.32);for(const a of [-1,1]){cushion(p,.22,.35,.75,c,a*.39,.64,0);for(const b of [-1,1])box(p,.055,.32,.055,wood,a*.28,.16,b*.25)}}
chair(-1.25,-1.65,0,0x39463d);chair(.8,.15,Math.PI/2,cream);chair(2.65,.15,-Math.PI/2,0x92a69a);
const rug=mesh(scene,new T.CylinderGeometry(1.45,1.45,.025,64),0xc7b8a2,1.65,.025,.45);rug.scale.z=.75;
mesh(scene,new T.CylinderGeometry(.42,.42,.065,48),wood,1.7,.48,1.05);mesh(scene,new T.CylinderGeometry(.06,.1,.45,24),brass,1.7,.24,1.05);
const shelf=new T.Group();shelf.position.set(2.55,0,-2.95);scene.add(shelf);box(shelf,1.45,2.5,.4,wood,0,1.25,0);for(let y=.22;y<2.5;y+=.48){box(shelf,1.35,.055,.48,0xb58a61,0,y,.07);for(let i=0;i<8;i++){const h=.23+.035*(i%4);box(shelf,.105,h,.26,[0x355d50,0xd4b68b,0x864f44,0x536d85][i%4],-.53+i*.15,y+.03+h/2,.17)}}
function plant(x,z){const group=new T.Group();group.position.set(x,0,z);scene.add(group);mesh(group,new T.CylinderGeometry(.23,.17,.36,40),0xb78362,0,.18,0);mesh(group,new T.CylinderGeometry(.215,.215,.025,40),0x49392f,0,.35,0);mesh(group,new T.TorusGeometry(.225,.018,8,40),0xd2a17c,0,.35,0).rotation.x=Math.PI/2;
for(let i=0;i<17;i++){const a=i*2.39996,h=.52+(i%6)*.115,rad=.17+(i%4)*.065;const base=new T.Vector3(0,.35,0),tip=new T.Vector3(Math.cos(a)*rad,h,Math.sin(a)*rad);const curve=new T.QuadraticBezierCurve3(base,new T.Vector3(tip.x*.3,h*.82,tip.z*.3),tip);mesh(group,new T.TubeGeometry(curve,10,.009,5,false),0x526e36,0,0,0);const leaf=new T.BufferGeometry(),pos=[],idx=[];for(let j=0;j<=16;j++){const t=j/16,w=.085*Math.sin(Math.PI*t);for(let k=0;k<=4;k++){const u=(k-2)/2;pos.push(u*w,t*.31,.07*Math.sin(Math.PI*t)*(1-u*u)+.05*t*t)}}for(let j=0;j<16;j++)for(let k=0;k<4;k++){const n=j*5+k;idx.push(n,n+1,n+5,n+1,n+6,n+5)}leaf.setAttribute('position',new T.Float32BufferAttribute(pos,3));leaf.setIndex(idx);leaf.computeVertexNormals();const m=mesh(group,leaf,[0x426b36,0x628b46,0x315c38][i%3],tip.x,tip.y,tip.z);m.rotation.set(.55+(i%3)*.2,a,.35*Math.sin(a));m.material.side=T.DoubleSide;m.material.roughness=.55;}}

plant(-3.1,-2.7);plant(3.2,-1.7);box(scene,.06,1.8,2.4,0xf6e6c6,-3.89,2.15,-.5);for(const z of [-1.7,-.5,.7])box(scene,.09,1.9,.055,wood,-3.82,2.15,z);for(const y of [1.22,2.15,3.08])box(scene,.09,.055,2.45,wood,-3.82,y,-.5);
for(const x of [-1.9,-.65,.6]){box(scene,.8,.65,.055,brass,x,2.4,-3.36);box(scene,.72,.57,.06,0xe4d9c2,x,2.4,-3.32);box(scene,.32,.32,.065,0x729080,x,2.4,-3.28)}
// Complete enclosed room, with entrance and lounge.
box(scene,.16,3.8,8,0x254d40,4,1.9,0);
box(scene,3.2,3.8,.16,0xe2d8c6,-2.4,1.9,3.92);
box(scene,3.2,3.8,.16,0xe2d8c6,2.4,1.9,3.92);
box(scene,1.6,1.35,.16,0xe2d8c6,0,3.125,3.92);
box(scene,1.48,2.43,.10,wood,0,1.215,3.88);
for(const x of [-.78,.78])box(scene,.09,2.5,.15,wood,x,1.25,3.82);
box(scene,1.65,.09,.15,wood,0,2.48,3.82);sphere(scene,.045,brass,.55,1.03,3.79);
box(scene,8,.12,8,0xf2eee3,0,3.8,0);
for(const z of [-2,1.7]){box(scene,2.2,.06,.65,0xe8dfce,0,3.69,z);const l=new T.PointLight(0xffefd7,12,8);l.position.set(0,3.45,z);scene.add(l)}
const sofa=new T.Group();sofa.position.set(-3.05,0,1.8);sofa.rotation.y=Math.PI/2;scene.add(sofa);
box(sofa,2.05,.26,.78,0x526e60,0,.32,0);for(const x of [-.48,.48]){cushion(sofa,.98,.28,.76,0x789183,x,.52,0);cushion(sofa,.98,.68,.26,0x789183,x,.84,-.32)}for(const x of [-1.02,1.02])cushion(sofa,.25,.5,.8,0x526e60,x,.65,0);
mesh(scene,new T.CylinderGeometry(.19,.19,.04,32),brass,-3.15,.04,3);mesh(scene,new T.CylinderGeometry(.025,.025,1.65,16),brass,-3.15,.85,3);mesh(scene,new T.ConeGeometry(.28,.35,32),cream,-3.15,1.7,3);
box(scene,.48,1.25,1.4,wood,3.65,.625,2.5);for(let z=2;z<3.2;z+=.4)box(scene,.025,.06,.13,brass,3.39,.9,z);
plant(3.1,3.1);
const clockFace=mesh(scene,new T.CylinderGeometry(.24,.24,.055,48),cream,1.45,2.65,3.79);clockFace.rotation.x=Math.PI/2;box(scene,.025,.15,.02,wood,1.45,2.71,3.75);box(scene,.13,.025,.02,wood,1.50,2.65,3.74);
for(const z of [-.7,.3,1.3]){box(scene,.055,.65,.52,brass,3.87,2.35,z);box(scene,.06,.57,.44,cream,3.83,2.35,z)}
// Interior finishing details.
for(const x of [-3.88,3.88])box(scene,.09,.13,7.3,wood,x,.065,.15);
for(const z of [-3.38,3.8])for(const x of [-2.4,2.4])box(scene,3.1,.13,.09,wood,x,.065,z);
box(scene,.36,.07,2.65,cream,-3.72,1.18,-.5);
for(const z of [-1.83,.83]){const g=new T.PlaneGeometry(.48,2.1,36,16);const a=g.attributes.position;for(let i=0;i<a.count;i++){const u=a.getX(i),v=a.getY(i);a.setZ(i,.065*Math.cos(u*65)*(1+.12*Math.cos(v*3)))}g.computeVertexNormals();const curtain=mesh(scene,g,0xc8b69b,-3.69,2.05,z);curtain.rotation.y=Math.PI/2;curtain.material.side=T.DoubleSide;curtain.material.map=surface('fabric');curtain.material.roughness=.95;}
for(const z of [2.05,2.55,3.05])box(scene,.025,.02,.4,0x49392f,3.38,.55,z);
for(const x of [-.7,.7])box(sofa,.34,.34,.17,cream,x,.79,-.12);
mesh(scene,new T.CylinderGeometry(.075,.055,.12,24),cream,1.65,.575,1.02);
box(scene,.24,.035,.16,0x355d50,1.88,.535,1.12);
for(const x of [-1.9,-.65,.6])box(scene,.35,.025,.08,wood,x,2.19,-3.25);
// Expand the floor plan without scaling furniture.
// Warm shelf lighting and more varied book spines.
for(const o of shelf.children){if(!o.isMesh)continue;const p=o.geometry.parameters;if(p.width===.105){o.scale.y=.85+((Math.round(o.position.x*100)+100)%7)*.045;for(const dy of [-.045,.055])box(o,.075,.009,.006,0xd4b68b,0,dy,.135)}}
for(let y=.22;y<2.1;y+=.48){const strip=box(shelf,1.25,.025,.025,0xffd49a,0,y+.43,.29);strip.material.emissive.setHex(0xffbd66);strip.material.emissiveIntensity=2;const glow=new T.PointLight(0xffbb72,.65,1.5);glow.position.set(0,y+.32,.42);shelf.add(glow)}
// Window fill and layered upholstery.
const windowLight=new T.PointLight(0xffe6c6,24,9);windowLight.position.set(-3.55,2.7,-.5);scene.add(windowLight);
// Desk accessories with visible small-scale detail.
box(desk,.42,.012,.27,0x526e60,-.48,.865,-.21);
box(desk,.35,.012,.23,0xe9e1d1,-.48,.88,-.21);
for(let i=0;i<5;i++)box(desk,.23,.002,.006,0xa5a39a,-.48,.888,-.29+i*.035);
mesh(desk,new T.CylinderGeometry(.065,.055,.12,24),0x526e60,.8,.93,.27);
for(let i=0;i<4;i++){const pen=mesh(desk,new T.CylinderGeometry(.008,.008,.18,8),[0x243b35,0xc4a36a,0x49392f,0x536d85][i],.77+i*.018,1.04,.27);pen.rotation.z=(i-1.5)*.12}
const roomScale=1.35;
for(const o of scene.children){
  o.position.x*=roomScale;o.position.z*=roomScale;
  if(o.isMesh&&o.geometry.type==='BoxGeometry'){
    const p=o.geometry.parameters;
    if(p.width>=7)o.scale.x*=roomScale;
    if(p.depth>=7)o.scale.z*=roomScale;
    if(p.height===3.8&&p.depth===.16&&p.width===3.2)o.scale.x*=roomScale;
    if(p.height===1.35&&p.depth===.16)o.scale.x*=roomScale;
  }
}
for(const o of scene.children){if(!o.isMesh)continue;const p=o.geometry.parameters;if(Math.abs(o.position.z-3.82*roomScale)<.001||Math.abs(o.position.z-3.79*roomScale)<.001||Math.abs(o.position.z-3.88*roomScale)<.001){if(o.position.y<2.5)o.position.x/=roomScale;}}
for(const x of [-.94,.94])box(scene,.29,2.5,.16,0xe2d8c6,x,1.25,3.92*roomScale);
// Fine decorative details and soft contact shading.
const contactCanvas=document.createElement('canvas');contactCanvas.width=contactCanvas.height=128;const cc=contactCanvas.getContext('2d'),cg=cc.createRadialGradient(64,64,5,64,64,64);cg.addColorStop(0,'rgba(28,20,13,.30)');cg.addColorStop(.55,'rgba(28,20,13,.13)');cg.addColorStop(1,'rgba(28,20,13,0)');cc.fillStyle=cg;cc.fillRect(0,0,128,128);const contactTex=new T.CanvasTexture(contactCanvas);
for(const [x,z,w,d] of [[-1.25,-.75,2.7,1.5],[.8,.15,1.3,1.3],[2.65,.15,1.3,1.3],[1.7,1.05,1.1,1.1],[-3.05,1.8,1.3,2.5]]){const m=new T.Mesh(new T.PlaneGeometry(w,d),new T.MeshBasicMaterial({map:contactTex,transparent:true,depthWrite:false,polygonOffset:true,polygonOffsetFactor:-2}));m.rotation.x=-Math.PI/2;m.position.set(x*roomScale,.042,z*roomScale);scene.add(m)}
// Cup handle, saucer and book pages.
const cupHandle=mesh(scene,new T.TorusGeometry(.046,.012,10,24),cream,1.73*roomScale,.58,1.02*roomScale);cupHandle.rotation.y=Math.PI/2;
mesh(scene,new T.CylinderGeometry(.11,.11,.015,40),cream,1.65*roomScale,.52,1.02*roomScale);
box(scene,.22,.022,.145,0xe8ddc6,1.88*roomScale,.535,1.12*roomScale);
scene.add(new T.HemisphereLight(0xfff0d9,0x596c60,1.25));const light=new T.DirectionalLight(0xffffff,2);light.position.set(2,3.45,3);light.castShadow=true;light.shadow.mapSize.set(2048,2048);light.shadow.bias=-.0003;light.shadow.normalBias=.018;light.shadow.radius=4;light.shadow.camera.near=.1;light.shadow.camera.far=22;light.shadow.camera.left=-7;light.shadow.camera.right=7;light.shadow.camera.top=7;light.shadow.camera.bottom=-7;scene.add(light);const warm=new T.PointLight(0xffe1b4,10);warm.position.set(-3,2,1);scene.add(warm);scene.traverse(o=>{if(o.isMesh){if(o.material.isMeshBasicMaterial)return;o.castShadow=true;o.receiveShadow=true;const m=o.material,c=m.color.getHex();if([wood,0xb58a61,0xb5a18a,0x49392f].includes(c)){m.map=surface('wood');m.roughness=.58}else if([cream,0x92a69a,0x789183,0x526e60,0xc7b8a2].includes(c)){m.map=surface('fabric');m.roughness=.94}else if([0x254d40,0xe2d8c6].includes(c)){m.map=surface('fabric');m.roughness=.98}else if(c===brass){m.metalness=.65;m.roughness=.35}if(o.geometry.type==='BoxGeometry'&&o.geometry.parameters.width>=7)o.castShadow=false;}});

// The character has its own orbit. The room tour and the walking camera
// retain their positions when the user switches out of the portrait.
const byId=id=>document.getElementById(id);
const mode=byId('free-mode'),controls=byId('walk-controls'),inspectButton=byId('inspect');
const tools=byId('actor-tools'),spin=byId('spin'),status=byId('live-status'),canvas=renderer.domElement;
const clamp=(v,a,b)=>Math.max(a,Math.min(b,v));
const origin=new T.Vector3(-.8,0,2.25);
const touches=new Map();
let film=false,filmTime=0,filmPlaying=false,filmRest=new Map();
let actor,mixer,drag=null,free=false,inspect=false,running=false,rotating=false,interacted=false;
let angle=0,zoom=0,tilt=0,t=0,last=performance.now(),px=0,pz=3.5,yaw=0,pitch=0;
let width=0,height=0,rotationLeft=0;
const stops=[
[0,0,1.65,3.25,-1.25,1.05,-.75,'Вход · рабочая зона'],
[4,-.15,1.65,1.65,-1.25,1.05,-.75,'Рабочий стол'],
[8,.1,1.65,.2,2.55,1.4,-2.95,'Библиотека'],
[12,-.1,1.65,-.65,1.7,.9,.45,'Зона консультаций'],
[16,.1,1.65,-.5,-3.05,.95,1.8,'Зона отдыха'],
[20,.2,1.65,.8,-3.89,2.15,-.5,'Окно и освещение'],
[24,0,1.65,.4,0,1.3,3.88,'Входная зона'],
[28,0,1.65,2.5,0,1.25,-1,'Общий вид']];


const filmButton=document.createElement('button');
filmButton.id='film-play';filmButton.textContent='Смотреть ролик · 30 секунд';filmButton.disabled=true;
play.before(filmButton);
const book=new T.Group();scene.add(book);
box(book,.23,.035,.16,0x355d50,0,0,0);box(book,.21,.023,.145,0xe8ddc6,0,.002,0);
const bookHome=new T.Vector3(-1.54,.87,-.659);book.position.copy(bookHome);
const ease=u=>{u=clamp(u,0,1);return u*u*(3-2*u)};
// Hyper3D uses left/right prefixes on the existing humanoid rig.
const joints={Thigh:'UpLeg',Shin:'Leg',Foot:'Foot',UpperArm:'Arm',Forearm:'ForeArm',Hand:'Hand'};
const bone=name=>{
 const [part,side]=name.split('.');
 const alias=side&&joints[part]?(side==='L'?'Left':'Right')+joints[part]:name;
 return actor?.getObjectByName(alias)||actor?.getObjectByName(name);
};
const expression=byId('expression');
let showingFace=false,expressionElapsed=0,expressionDuration=0;
function facePreview(on){
 showingFace=on;
 expressionElapsed=0;
 expression.setAttribute('aria-pressed',String(on));
 expression.textContent=on?'Остановить мимику':'Мимика · 8 сек';
 mixer?.setTime(0);
 if(on){spinMode(false);angle=-.103;tilt=0;zoom=1;}
}
expression.onclick=()=>{facePreview(!showingFace);draw()};
function restoreFilm(){if(!actor)return;for(const [b,q] of filmRest)b.quaternion.copy(q);actor.position.copy(origin);actor.rotation.y=0;book.position.copy(bookHome);book.rotation.set(0,0,0);mixer?.setTime(0);}
function aim(name,child,target,weight=1){
 const b=bone(name),c=bone(child);if(!b||!c)return;
 actor.updateMatrixWorld(true);
 const p=b.getWorldPosition(new T.Vector3()),v=c.getWorldPosition(new T.Vector3()).sub(p).normalize(),d=target.clone().sub(p).normalize();
 if(v.lengthSq()<.001||d.lengthSq()<.001)return;
 const q=new T.Quaternion().setFromUnitVectors(v,d),w=b.getWorldQuaternion(new T.Quaternion()),parent=b.parent.getWorldQuaternion(new T.Quaternion());
 const local=parent.invert().multiply(q.multiply(w));b.quaternion.slerp(local,weight);
}
function filmPose(t){
 if(!actor)return;
 for(const [b,q] of filmRest)b.quaternion.copy(q);
 mixer?.setTime(t);
 const keys=[[0,-.8,2.95],[5,-.8,1.1],[9,-1.78,-.235],[20,-1.78,-.235],[25,-.65,1.5],[30,-.65,1.5]];
 let k=0;while(k<keys.length-2&&t>keys[k+1][0])k++;
 const a=keys[k],b=keys[k+1],u=ease((t-a[0])/(b[0]-a[0])),moving=k===0||k===1||k===3;
 const x=T.MathUtils.lerp(a[1],b[1],u),z=T.MathUtils.lerp(a[2],b[2],u);
 const walk=moving?Math.sin(Math.PI*clamp((t-a[0])/.4,0,.5))*Math.sin(Math.PI*clamp((b[0]-t)/.4,0,.5)):0;
 const phase=2*Math.PI*(k===0?2.5:k===1?1.5:2.5)*u;
 actor.position.set(x,.009*walk*Math.abs(Math.sin(phase))-.009*walk,z);
 const heading=Math.PI+.64*ease((t-4)/2)-.64*ease((t-8)/1.1)-(Math.PI-.535)*ease((t-18.55)/1.65)-.535*ease((t-24.1)/1.24);
 actor.rotation.y=heading;
 actor.updateMatrixWorld(true);
 const forward=new T.Vector3(Math.sin(heading),0,Math.cos(heading));
 const left=new T.Vector3(Math.cos(heading),0,-Math.sin(heading));
 for(const [side,sign] of [['.L',1],['.R',-1]]){
  if(walk<.001)continue;
  const thigh=bone('Thigh'+side),shin=bone('Shin'+side),arm=bone('UpperArm'+side);
  if(thigh&&shin&&arm){
   const p=thigh.getWorldPosition(new T.Vector3());
   aim('Thigh'+side,'Shin'+side,p.clone().add(new T.Vector3(0,-.43,0)).addScaledVector(forward,.176*walk*Math.sin(phase)*sign),walk);
   const q=shin.getWorldPosition(new T.Vector3());
   aim('Shin'+side,'Foot'+side,q.clone().add(new T.Vector3(0,-.43,0)).addScaledVector(forward,-.18*walk*Math.max(0,Math.cos(phase)*sign)),walk);
   const r=arm.getWorldPosition(new T.Vector3());
   aim('UpperArm'+side,'Forearm'+side,r.clone().add(new T.Vector3(0,-.29,0)).addScaledVector(forward,-.10*walk*Math.sin(phase)*sign).addScaledVector(left,.085*sign),walk);
  }
 }
 const reach=ease((t-9)/1.5)*(1-ease((t-17)/1.5));
 if(reach>0){
  const target=bookHome.clone().lerp(new T.Vector3(-1.575,1.20,-.61),ease((t-11)/2)*(1-ease((t-15)/2)));
  const shoulder=bone('UpperArm.R').getWorldPosition(new T.Vector3());
  const elbow=bone('Forearm.R').getWorldPosition(new T.Vector3());
  const wrist=bone('Hand.R').getWorldPosition(new T.Vector3());
  const upper=shoulder.distanceTo(elbow),lower=elbow.distanceTo(wrist);
  const towards=target.clone().sub(shoulder);
  const length=clamp(towards.length(),Math.abs(upper-lower)+.001,upper+lower-.002);
  towards.normalize();
  const along=(length*length+upper*upper-lower*lower)/(2*length);
  const pole=new T.Vector3(.38,-1,.27);
  pole.addScaledVector(towards,-pole.dot(towards)).normalize();
  const pivot=shoulder.addScaledVector(towards,along).addScaledVector(pole,Math.sqrt(Math.max(0,upper*upper-along*along)));
  aim('UpperArm.R','Forearm.R',pivot,reach);
  aim('Forearm.R','Hand.R',target,reach);
  actor.updateMatrixWorld(true);
  if(t>=10.5&&t<=17){
    book.position.copy(target);
    book.rotation.set(-.42*ease((t-11)/2)*(1-ease((t-15)/2)),0,0);
  }
  else {book.position.copy(bookHome);book.rotation.set(0,0,0);}
 }else {book.position.copy(bookHome);book.rotation.set(0,0,0);}
 if(t>25){const p=bone('UpperArm.R')?.getWorldPosition(new T.Vector3());if(p)aim('UpperArm.R','Forearm.R',p.add(new T.Vector3(-.22,-.13,.18)),Math.sin(Math.PI*ease((t-25)/5)));}
 actor.updateMatrixWorld(true);
}
filmButton.onclick=()=>{
 if(!actor)return;
 if(film&&filmPlaying){filmPlaying=false;filmButton.textContent='Продолжить ролик';return;}
 if(!film){switchView('tour');film=true;filmTime=0;caption.hidden=true;seek.hidden=false;byId('clock').hidden=false;seek.max=30;filmRest.clear();mixer?.setTime(0);actor.traverse(o=>{if(o.isBone)filmRest.set(o,o.quaternion.clone())});}
 if(filmTime>=30)filmTime=0;
 filmPlaying=true;filmButton.textContent='Пауза ролика';draw();
};

// A large soft key and fill follow the lens to keep eyelids, lips and the nose
// readable as the viewer orbits. Keep the studio's specular highlights.
function portraitMaterial(material){
  if(!material.isMeshStandardMaterial || material.metalness>.35 || material.emissive.getHex()!==0)return;
  if(material.normalMap)material.normalScale.multiplyScalar(.48);
  const hair=material.name==='Espresso', eye=/Sclera|chestnut/.test(material.name);
  material.toneMapped=false;
  material.customProgramCacheKey=()=> 'portrait3-'+material.name;
  material.onBeforeCompile=shader=>{
    shader.fragmentShader=shader.fragmentShader.replace('#include <opaque_fragment>',`
      vec3 N=normalize(normal);
      vec3 V=normalize(vViewPosition);
      vec3 K=normalize(vec3(-.78,.74,.77));
      float key=smoothstep(-.35,1.,dot(N,K));
      float edge=pow(1.-clamp(dot(N,V),0.,1.),2.5);
      float rim=smoothstep(.02,.93,dot(N,normalize(vec3(.86,.6,-.36))));
      vec3 base=diffuseColor.rgb;
      float skin=smoothstep(.03,.17,base.r-base.b);
      vec3 fill=vec3(.31,.33,.41)+vec3(.088,.064,.05)*max(0.,-N.y);
      vec3 lightColor=fill+key*vec3(.95,.845,.74);
      vec3 result=base*lightColor;
      result+=base*skin*vec3(.18,.044,.02)*(1.-key);
      result+=vec3(1.,.79,.56)*rim*(.045+.23*edge);
      float spec=max(0.,dot(N,normalize(K+V)));
      result+=vec3(1.,.91,.82)*pow(spec,${hair?'34.':eye?'85.':'18.'})*${hair?'.049':eye?'.115':'.021'};
      result+=edge*vec3(.019,.024,.035);
      outgoingLight=mix(result,outgoingLight,.18);
      #include <opaque_fragment>
    `);
  };
}
function spinMode(active){
  rotating=active;
  rotationLeft=Math.PI*2;
  spin.textContent=active?'Остановить поворот':'Поворот 360°';
  spin.setAttribute('aria-pressed',String(active));
}

function switchView(view){
  facePreview(false);
  if(film){film=false;filmPlaying=false;restoreFilm();filmButton.textContent='Смотреть ролик · 30 секунд';seek.max=28;}
  interacted=true;
  free=view==='walk';
  inspect=view==='actor' && !!actor;
  running=false;
  spinMode(false);
  touches.clear();
  drag=null;
  caption.hidden=inspect;
  controls.hidden=!free;
  tools.hidden=!inspect;
  inspectButton.hidden=!actor||inspect;
  mode.textContent=free?'Вернуться к экскурсии':'Свободный осмотр кабинета';
  play.textContent='Экскурсия по кабинету';
  canvas.style.touchAction=inspect||free?'none':'auto';
  seek.hidden=byId('clock').hidden=inspect||free;
  if(actor)status.textContent=inspect?'Поверните Антона пальцем или мышью. Нажмите «Мимика», чтобы увидеть улыбку и движение глаз.':'Антон Смысло́в · 3D в кабинете';
  if(inspect){angle=-.103;zoom=tilt=0;}
  draw();
}

function portrait(){
  const targetY=.902+zoom*.675;
  const elevation=tilt+.047*(1-zoom);
  const span=(2.02-1.55*zoom)*Math.max(1,.50/camera.aspect);
  const radius=2.16;
  camera.fov=T.MathUtils.radToDeg(2*Math.atan(span/(2*radius)));
  camera.position.set(origin.x+radius*Math.sin(angle)*Math.cos(elevation),
    origin.y+targetY+radius*Math.sin(elevation),origin.z+radius*Math.cos(angle)*Math.cos(elevation));
  camera.lookAt(origin.x,targetY,origin.z);
  byId('whole').setAttribute('aria-pressed',String(zoom===0));
  byId('face').setAttribute('aria-pressed',String(zoom===1));
}

function draw(){
  const w=host.clientWidth,h=host.clientHeight;
  if(!w||!h)return;
  if(width!==w||height!==h){
    width=w;height=h;
    renderer.setSize(w,h,false);
    camera.aspect=w/h;
  }
  camera.fov=65;
  if(film){
    filmPose(filmTime);
    const p=actor.position;const a=1.22-.52*ease(filmTime/5)+.36*ease((filmTime-5)/4)-.87*ease((filmTime-17)/7);
    const closeUp=ease((filmTime-25)/4);
    camera.fov=50-32*closeUp;
    camera.position.set(p.x+2.25*Math.sin(a),1.3+.32*closeUp,p.z+2.25*Math.cos(a));
    camera.lookAt(p.x,.92+.58*closeUp,p.z);
    seek.value=filmTime;byId('clock').textContent=filmTime.toFixed(1)+' / 30 с';
  }else if(inspect){
    portrait();
  }else if(free){
    camera.position.set(px,1.65,pz);
    camera.lookAt(px+Math.sin(yaw)*Math.cos(pitch),1.65+Math.sin(pitch),pz-Math.cos(yaw)*Math.cos(pitch));
    caption.textContent='Свободный осмотр';
  }else{
    let k=0;
    while(k<stops.length-2&&t>stops[k+1][0])k++;
    const a=stops[k],b=stops[k+1],u=clamp((t-a[0])/(b[0]-a[0]),0,1),q=u*u*(3-2*u);
    const lerp=j=>a[j]+(b[j]-a[j])*q;
    camera.position.set(lerp(1)*roomScale,lerp(2)+.012*Math.sin(t*7),lerp(3)*roomScale);
    camera.lookAt(lerp(4)*roomScale,lerp(5),lerp(6)*roomScale);
    caption.textContent=u<.5?a[7]:b[7];
    seek.value=t;
    byId('clock').textContent=t.toFixed(1)+' / 28 с';
  }
  camera.updateProjectionMatrix();
  renderer.render(scene,camera);
}

function tick(now){
  const dt=Math.min(.12,(now-last)/1000);
  last=now;
  if(inspect&&showingFace){
    expressionElapsed+=dt;
    if(expressionElapsed>=expressionDuration)facePreview(false);
    else mixer.setTime(expressionElapsed);
    draw();
  }else if(film){if(filmPlaying){filmTime=Math.min(30,filmTime+dt);if(filmTime>=30){filmPlaying=false;filmButton.textContent='Смотреть ролик снова';}draw();}}else if(inspect&&rotating){
    const step=Math.min(rotationLeft,dt*Math.PI/8);
    angle-=step;
    rotationLeft-=step;
    if(rotationLeft<=0){spinMode(false);mixer?.setTime(0)}
    else mixer?.update(dt);
    draw();
  }else if(running){
    t=Math.min(28,t+dt);
    mixer?.setTime(t);
    if(t>=28){running=false;play.textContent='Воспроизвести снова'}
    draw();
  }
  requestAnimationFrame(tick);
}

byId('whole').onclick=()=>{spinMode(false);zoom=0;tilt=0;draw()};
byId('face').onclick=()=>{spinMode(false);zoom=1;tilt=0;draw()};
spin.onclick=()=>{facePreview(false);spinMode(!rotating)};
inspectButton.onclick=()=>switchView('actor');
mode.onclick=()=>switchView(free?'tour':'walk');
play.onclick=()=>{
  if(free||inspect||film)switchView('tour');
  interacted=true;
  if(t>=28)t=0;
  running=!running;
  play.textContent=running?'Пауза':'Продолжить экскурсию';
  draw();
};
seek.oninput=()=>{
  interacted=true;
  if(film){filmTime=Number(seek.value);draw();return;}
  t=Number(seek.value);
  mixer?.setTime(t);
  draw();
};

const separation=()=>{
  const [a,b]=[...touches.values()];
  return a&&b?Math.hypot(a.x-b.x,a.y-b.y):0;
};
canvas.addEventListener('pointerdown',e=>{
  if(!inspect)return;
  spinMode(false);
  touches.set(e.pointerId,{x:e.clientX,y:e.clientY});
  canvas.setPointerCapture(e.pointerId);
});
canvas.addEventListener('pointermove',e=>{
  const before=touches.get(e.pointerId);
  if(!inspect||!before)return;
  const span=separation();
  touches.set(e.pointerId,{x:e.clientX,y:e.clientY});
  if(touches.size===1){
    angle-=(e.clientX-before.x)*Math.PI*2/Math.max(250,width);
    tilt=clamp(tilt+(e.clientY-before.y)*.003,-.20,.22);
  }else if(span){
    zoom=clamp(zoom+(separation()-span)/155,0,1);
  }
  draw();
});
for(const event of ['pointerup','pointercancel','lostpointercapture']){
  canvas.addEventListener(event,e=>touches.delete(e.pointerId));
}
canvas.addEventListener('wheel',e=>{
  if(!inspect)return;
  e.preventDefault();
  zoom=clamp(zoom-e.deltaY*.0019,0,1);
  draw();
},{passive:false});

const obstacles=[[-1.25,-.75,1.05,.48],[-1.25,-1.65,.48,.48],[.8,.15,.57,.57],[2.65,.15,.57,.57],[1.7,1.05,.42,.42],[2.55,-2.95,.75,.27],[-3.05,1.8,.46,1.15],[3.65,2.5,.3,.75],[-3.15,3,.25,.25],[-3.1,-2.7,.3,.3],[3.2,-1.7,.3,.3],[3.1,3.1,.3,.3]];
function clear(x,z){if(actor&&Math.hypot(x-origin.x,z-origin.z)<.47)return false;return !obstacles.some(([a,b,w,d])=>Math.abs(x-a*roomScale)<w+.19&&Math.abs(z-b*roomScale)<d+.19)}
function move(forward,side){if(!free)return;const x=clamp(px+Math.sin(yaw)*forward+Math.cos(yaw)*side,-4.65,4.65),z=clamp(pz-Math.cos(yaw)*forward+Math.sin(yaw)*side,-4.1,4.65);if(clear(x,pz))px=x;if(clear(px,z))pz=z;draw()}
window.addEventListener('keydown',e=>{if(!free||/INPUT|TEXTAREA|BUTTON/.test(e.target.tagName))return;const key=e.key.toLowerCase(),steps={w:[.25,0],s:[-.25,0],a:[0,-.25],d:[0,.25],arrowup:[.25,0],arrowdown:[-.25,0],arrowleft:[0,-.25],arrowright:[0,.25]};if(steps[key]){e.preventDefault();move(...steps[key])}});
for(const button of controls.querySelectorAll('[data-step]'))button.onclick=()=>{const [f,s]=button.dataset.step.split(',').map(Number);move(f,s)};
document.getElementById('walk-reset').onclick=()=>{px=0;pz=3.5;yaw=0;pitch=0;draw()};
renderer.domElement.addEventListener('pointerdown',e=>{if(!free)return;drag={id:e.pointerId,x:e.clientX,y:e.clientY};renderer.domElement.setPointerCapture(e.pointerId)});
renderer.domElement.addEventListener('pointermove',e=>{if(!free||!drag||drag.id!==e.pointerId)return;yaw-=(e.clientX-drag.x)*.006;pitch=clamp(pitch+(e.clientY-drag.y)*.006,-1.35,1.35);drag.x=e.clientX;drag.y=e.clientY;draw()});
for(const event of ['pointerup','pointercancel','lostpointercapture'])renderer.domElement.addEventListener(event,()=>drag=null);
renderer.domElement.addEventListener('wheel',e=>{if(!free)return;e.preventDefault();move(e.deltaY<0?.25:-.25,0)},{passive:false});

async function loadAnton(){
  status.textContent='Загружаем 3D-модель Антона…';
  const timer=new AbortController();
  const timeout=setTimeout(()=>timer.abort(),35000);
  try{
    const [{GLTFLoader},{MeshoptDecoder},response]=await Promise.all([
      import('https://cdn.jsdelivr.net/npm/three@0.170.0/examples/jsm/loaders/GLTFLoader.js'),
      import('https://cdn.jsdelivr.net/npm/three@0.170.0/examples/jsm/libs/meshopt_decoder.module.js'),
      fetch(new URL('./anton-v3.glb?v=portrait3',import.meta.url),{signal:timer.signal})
    ]);
    if(!response.ok)throw Error('GLB '+response.status);
    const data=await response.arrayBuffer();
    const model=await new GLTFLoader().setMeshoptDecoder(MeshoptDecoder).parseAsync(data,'');
    const root=model.scene;
    root.updateMatrixWorld(true);
    const bounds=new T.Box3().setFromObject(root,true);
    const size=bounds.getSize(new T.Vector3()),center=bounds.getCenter(new T.Vector3());
    if(!Number.isFinite(size.y)||size.y<=0)throw Error('Некорректная геометрия');
    const scale=1.78/size.y;
    actor=new T.Group();
    root.scale.multiplyScalar(scale);
    root.position.multiplyScalar(scale).sub(new T.Vector3(center.x*scale,bounds.min.y*scale,center.z*scale));
    actor.add(root);
    actor.position.copy(origin);
    actor.traverse(o=>{
      if(!o.isMesh)return;
      o.castShadow=true;o.receiveShadow=false;
      // Preserve the authored normals and different roughness values for hair, eyes and fabric.
      for(const m of (Array.isArray(o.material)?o.material:[o.material])){
        portraitMaterial(m);
        if(m.map){m.map.colorSpace=T.SRGBColorSpace;m.map.anisotropy=Math.min(8,renderer.capabilities.getMaxAnisotropy());}
      }
    });
    scene.add(actor);
    // Keep a soft fill and a rim at the standing mark.
    const portraitFill=new T.DirectionalLight(0xfff4e9,.65);
    const portraitRim=new T.DirectionalLight(0xdce9ff,.45);
    portraitFill.position.set(origin.x-1.3,2.4,origin.z+2.2);
    portraitRim.position.set(origin.x+1.4,2.2,origin.z-.8);
    portraitFill.target=actor;portraitRim.target=actor;
    scene.add(portraitFill,portraitRim);
    const compatible=['Thigh.L','Shin.L','UpperArm.R','Forearm.R','Hand.R'].every(n=>bone(n)?.isBone);
    filmButton.disabled=!compatible;
    if(!compatible){filmButton.textContent='Ролик: требуется адаптация скелета';}
    for(const x of [-.114,.114]){
      const shadow=new T.Mesh(new T.PlaneGeometry(.28,.43),new T.MeshBasicMaterial({
        map:contactTex,transparent:true,depthWrite:false,polygonOffset:true,polygonOffsetFactor:-1
      }));
      shadow.rotation.x=-Math.PI/2;
      shadow.position.set(origin.x+x,.004,origin.z+.055);
      actor.add(shadow);
    }
    const portraitClip=T.AnimationClip.findByName(model.animations,'Portrait');
    if(portraitClip){
      // Leave the legs and arms free for the walk and the book shot.
      const tracks=portraitClip.tracks.filter(t=>t.name.endsWith('.morphTargetInfluences')||/^(Head|Neck|Spine2)\.quaternion$/.test(t.name));
      expressionDuration=portraitClip.duration;
      mixer=new T.AnimationMixer(actor);
      mixer.clipAction(new T.AnimationClip('Face',expressionDuration,tracks)).play();
      expression.disabled=false;
    }
    if(!interacted)switchView('actor');
    else{inspectButton.hidden=false;status.textContent='Антон Смысло́в · 3D в кабинете';draw()}
  }catch(error){
    console.error(error);
    status.textContent='Модель Антона не загрузилась. Кабинет доступен.';
    const retry=document.createElement('button');
    retry.textContent='Загрузить Антона ещё раз';
    retry.onclick=loadAnton;
    status.append(retry);
  }finally{clearTimeout(timeout)}
}
new ResizeObserver(draw).observe(host);
draw();
requestAnimationFrame(tick);
loadAnton();
}catch(e){document.getElementById('live-status').textContent='Не удалось запустить 3D: '+e.message;}
