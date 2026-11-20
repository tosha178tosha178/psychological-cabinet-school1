(function(global){
 "use strict";
 const clamp=(v,a,b)=>Math.max(a,Math.min(b,v));
 const strokesOf=cell=>Array.isArray(cell?.strokes)?cell.strokes.filter(s=>Array.isArray(s?.points)&&s.points.length):[];
 const pointsOf=stroke=>stroke.points.map(p=>[clamp(Number(p?.[0])||0,0,1),clamp(Number(p?.[1])||0,0,1)]);
 const length=points=>{let n=0;for(let i=1;i<points.length;i++)n+=Math.hypot(points[i][0]-points[i-1][0],points[i][1]-points[i-1][1]);return n;};
 const bbox=points=>{if(!points.length)return null;let minX=Infinity,maxX=-Infinity,minY=Infinity,maxY=-Infinity;for(const [x,y] of points){minX=Math.min(minX,x);maxX=Math.max(maxX,x);minY=Math.min(minY,y);maxY=Math.max(maxY,y);}return {minX,maxX,minY,maxY,w:maxX-minX,h:maxY-minY,cx:(minX+maxX)/2,cy:(minY+maxY)/2};};
 const segment=(a,b)=>({a,b,len:Math.hypot(b[0]-a[0],b[1]-a[1]),angle:Math.atan2(b[1]-a[1],b[0]-a[0])});
 const segments=strokes=>strokes.flatMap(s=>{const p=pointsOf(s),out=[];for(let i=1;i<p.length;i++){const z=segment(p[i-1],p[i]);if(z.len>.012)out.push(z);}return out;});
 const near=(a,b,t=.12)=>Math.hypot(a[0]-b[0],a[1]-b[1])<=t;
 const closed=stroke=>{const p=pointsOf(stroke);return p.length>=6&&near(p[0],p[p.length-1],.16);};
 const taskResult=(status,reason,confidence)=>({status,reason,confidence});
 function resolveWeekday(timing){
  const supplied=String(timing?.weekday_name||"").trim().toLocaleLowerCase("ru-RU");
  if(["понедельник","вторник","среда","четверг","пятница","суббота","воскресенье"].includes(supplied))return supplied;
  const raw=timing?.started_at||timing?.date||timing?.startedAt;
  if(!raw)return "";
  const date=new Date(raw);if(!Number.isFinite(date.getTime()))return "";
  try{return new Intl.DateTimeFormat("ru-RU",{weekday:"long",timeZone:"Europe/Moscow"}).format(date).toLocaleLowerCase("ru-RU");}catch(_){return "";}
 }
 function strokeStats(strokes){
  const all=strokes.flatMap(pointsOf),box=bbox(all),segs=segments(strokes);
  const horizontal=segs.filter(s=>Math.abs(s.angle)<.24||Math.abs(Math.abs(s.angle)-Math.PI)<.24);
  const vertical=segs.filter(s=>Math.abs(Math.abs(s.angle)-Math.PI/2)<.24);
  const diagonal=segs.filter(s=>Math.abs(s.angle)>.42&&Math.abs(s.angle)<1.18||Math.abs(s.angle)>1.96&&Math.abs(s.angle)<2.72);
  return {all,box,segs,horizontal,vertical,diagonal};
 }
 function cornerCount(points){
  if(points.length<6)return 0;const clean=[];
  for(const p of points){if(!clean.length||!near(clean[clean.length-1],p,.035))clean.push(p);}
  if(clean.length>2&&near(clean[0],clean[clean.length-1],.16))clean.pop();
  if(clean.length<4)return 0;let turns=0;
  for(let i=0;i<clean.length;i++){
   const a=clean[(i+clean.length-1)%clean.length],b=clean[i],c=clean[(i+1)%clean.length];
   const ab=Math.atan2(b[1]-a[1],b[0]-a[0]),bc=Math.atan2(c[1]-b[1],c[0]-b[0]);
   const turn=Math.abs(Math.atan2(Math.sin(bc-ab),Math.cos(bc-ab)));
   if(turn>.48)turns++;
  }
  return turns;
 }
 function closedShapes(strokes){
  return strokes.filter(closed).map(stroke=>{
   const p=pointsOf(stroke),b=bbox(p),corners=cornerCount(p),ratio=b&&b.h?b.w/b.h:0;
   const round=!!b&&ratio>.62&&ratio<1.55&&p.length>=8&&(corners===0||corners>=5);
   const triangle=!!b&&corners>=2&&corners<=5&&b.w>.13&&b.h>.13&&!round;
   const quadrilateral=!!b&&corners>=3&&corners<=7&&b.w>.12&&b.h>.12&&!round;
   const axisAligned=!!b&&Math.min(Math.abs(ratio-1),Math.abs(ratio-1.5),Math.abs(ratio-.67))<.65;
   return {stroke,points:p,box:b,corners,round,triangle,quadrilateral,axisAligned};
  });
 }
 function intersects(a,b,pad=.02){return !!a&&!!b&&a.minX<=b.maxX+pad&&a.maxX>=b.minX-pad&&a.minY<=b.maxY+pad&&a.maxY>=b.minY-pad;}
 function contourCrosses(a,b){
  const orient=(p,q,r)=>(q[0]-p[0])*(r[1]-p[1])-(q[1]-p[1])*(r[0]-p[0]);
  const cross=(p1,p2,q1,q2)=>{const a1=orient(p1,p2,q1),a2=orient(p1,p2,q2),b1=orient(q1,q2,p1),b2=orient(q1,q2,p2);return a1*a2<-.00001&&b1*b2<-.00001;};
  const x=a.points,y=b.points;
  for(let i=1;i<x.length;i++)for(let j=1;j<y.length;j++)if(cross(x[i-1],x[i],y[j-1],y[j]))return true;
  return false;
 }
 function isGeLetter(stats){
  const b=stats.box;if(!b||b.w<.08||b.h<.08)return false;
  const top=stats.horizontal.some(s=>{const y=(s.a[1]+s.b[1])/2;return Math.abs(s.a[0]-s.b[0])>=b.w*.5&&y<=b.minY+b.h*.28;});
  const left=stats.vertical.some(s=>{const x=(s.a[0]+s.b[0])/2,lo=Math.min(s.a[1],s.b[1]),hi=Math.max(s.a[1],s.b[1]);return hi-lo>=b.h*.5&&x<=b.minX+b.w*.3&&lo<=b.minY+b.h*.3;});
  return top&&left;
 }
 function lineCoverage(list,axis){let maximum=0;for(const s of list){const v=axis==="x"?Math.abs(s.b[0]-s.a[0]):Math.abs(s.b[1]-s.a[1]);maximum=Math.max(maximum,v);}return maximum;}
 function underlineBelow(strokes,box){
  return strokes.some(stroke=>{
   if(closed(stroke))return false;
   const p=pointsOf(stroke),bb=bbox(p);if(!bb)return false;
   const overlapsX=bb.maxX>=box.minX-.04&&bb.minX<=box.maxX+.04;
   const below=bb.cy>box.maxY+.004&&bb.cy<box.maxY+.13;
   const horizontal=bb.w>=Math.max(.07,box.w*.55)&&bb.h<Math.max(.035,box.h*.32);
   return overlapsX&&below&&horizontal;
  });
 }
 function isCrossingStroke(stroke,box){
  const p=pointsOf(stroke),bb=bbox(p);if(!bb||!box||p.length<2)return false;
  const width=Math.max(.001,box.w),height=Math.max(.001,box.h);
  const inside=p.filter(q=>q[0]>=box.minX-.02&&q[0]<=box.maxX+.02&&q[1]>=box.minY-.02&&q[1]<=box.maxY+.02);
  if(inside.length<2)return false;
  // Зачёркивание может быть горизонтальным, вертикальным или диагональным.
  // Требуем, чтобы штрих действительно проходил через заметную часть круга,
  // а не просто касался его или оставлял короткую случайную отметку.
  const horizontalPass=bb.w>=width*.58&&bb.h<=height*.48&&bb.cy>=box.minY+height*.2&&bb.cy<=box.maxY-height*.2;
  const verticalPass=bb.h>=height*.58&&bb.w<=width*.48&&bb.cx>=box.minX+width*.2&&bb.cx<=box.maxX-width*.2;
  const diagonalPass=bb.w>=width*.42&&bb.h>=height*.42;
  return horizontalPass||verticalPass||diagonalPass;
 }
 function isArrow(stroke){
  const p=pointsOf(stroke);if(p.length<3||length(p)<.045)return false;
  const end=p[p.length-1],prev=p[p.length-2],bb=bbox(p);if(!bb)return false;
  const tail=p[0],dx=end[0]-prev[0],dy=end[1]-prev[1];
  const nearEnd=p.slice(0,-1).filter(q=>Math.hypot(q[0]-end[0],q[1]-end[1])<.11);
  return nearEnd.length>=2&&Math.hypot(end[0]-tail[0],end[1]-tail[1])>.08&&(Math.abs(dx)+Math.abs(dy)>.005);
 }
 function recognizeSimpleDigit(strokes){
  const stats=strokeStats(strokes),b=stats.box,shapes=closedShapes(strokes);
  if(!b||!strokes.length)return {digit:null,confidence:0,reason:"Нет штрихов для распознавания цифры."};
  const loops=shapes.filter(s=>s.round);
  if(loops.length){
   const loop=loops.sort((a,z)=>z.box.w*z.box.h-a.box.w*a.box.h)[0];
   const tail=strokes.some(stroke=>{
    const q=pointsOf(stroke),bb=bbox(q);if(!bb||q.length<2)return false;
    const aligned=Math.abs(bb.cx-loop.box.cx)<Math.max(.08,loop.box.w*.8);
    const extendsDown=bb.maxY>loop.box.maxY+.035||bb.minY<loop.box.minY-.035;
    const vertical=bb.h>bb.w*1.25;
    return aligned&&extendsDown&&vertical;
   });
   if(tail&&loop.box.cy<b.cy+b.h*.62)return {digit:"9",confidence:.76,reason:"Обнаружена округлая верхняя петля и продолжающийся вниз штрих — структура рукописной цифры 9."};
  }
  const vertical=stats.vertical.filter(s=>s.len>.08);
  const verticalCoverage=vertical.reduce((m,s)=>Math.max(m,Math.abs(s.b[1]-s.a[1])),0);
  const diagonal=stats.diagonal.filter(s=>s.len>.025);
  const closedCount=shapes.length;
  if(b.h>.13&&b.h>Math.max(.025,b.w)*1.35&&verticalCoverage>b.h*.55&&closedCount===0&&diagonal.length<=2){
   return {digit:"1",confidence:.72,reason:"Преобладает высокий вертикальный штрих без замкнутой петли — структура рукописной цифры 1."};
  }
  return {digit:null,confidence:.18,reason:"Контур не соответствует достаточно надёжно распознаваемым здесь вариантам цифр 1 или 9."};
 }
 function analyzeCell(task,cell,timing){
  const strokes=strokesOf(cell),stats=strokeStats(strokes),b=stats.box,shapes=closedShapes(strokes);
  const loops=shapes.filter(s=>s.box),rounds=loops.filter(s=>s.round),triangles=loops.filter(s=>s.triangle),quads=loops.filter(s=>s.quadrilateral);
  if(task===8){
   const weekday=resolveWeekday(timing);
   if(!weekday)return taskResult("review","Не удалось определить день недели по дате начала конкретного тестирования. Ячейка № 10 не оценивается автоматически.",0);
   if(!strokes.length)return weekday==="среда"?taskResult("correct","Среда: ячейка оставлена пустой — это правильный ответ.",1):taskResult("wrong","Не среда: в ячейке должна быть буква «Г», но она пустая.",1);
   if(weekday==="среда")return taskResult("wrong","Среда: ячейка должна оставаться пустой, но в ней есть рисунок.",1);
   return isGeLetter(stats)?taskResult("correct","Не среда: обнаружена базовая структура заглавной буквы «Г» — вертикаль слева и горизонталь сверху.",.82):taskResult("review","Не среда: ожидается буква «Г», но локальная проверка не смогла надёжно распознать её написание.",.25);
  }
  if(!strokes.length)return taskResult("wrong","Ячейка пустая, хотя в этом задании требуется ответ.",1);
  switch(task){
   case 1:return taskResult("review","Ожидаются буквы «СЬ». Без локальной модели распознавания рукописного текста нельзя надёжно отличить их от похожих штрихов.",0);
   case 2:{
    if(rounds.length>=2)return taskResult("review","Обнаружены обводки, но без распознавания цифр нельзя подтвердить, что обведены именно 1 и 3, а 6 оставлена без обводки.",.45);
    return taskResult("review","Нужно распознать цифры 1, 6, 3 и проверить обводку нечётных. Геометрии штрихов недостаточно для надёжного вывода.",.2);
   }
   case 3:return taskResult("review","Ожидается слово «рап» (слово «пар» наоборот). Рукописное слово пока не распознаётся надёжно локальным геометрическим анализом.",0);
   case 4:{
    const h=stats.horizontal.filter(s=>s.len>.22),v=stats.vertical.filter(s=>s.len>.22);
    if(h.length>=2&&v.length>=2&&lineCoverage(h,"x")>.45&&lineCoverage(v,"y")>.45)return taskResult("correct","Обнаружены две протяжённые горизонтальные и две вертикальные линии — структура прямоугольника 3 × 3 присутствует.",.82);
    if(h.length+v.length<3)return taskResult("wrong","Не обнаружено достаточного количества линий для прямоугольника, разделённого на 9 частей.",.8);
    return taskResult("review","Сетка нарисована не вполне однозначно; проверьте наличие двух горизонтальных и двух вертикальных разделителей.",.4);
   }
   case 5:{
    const ordered=rounds.slice().sort((a,c)=>a.box.cx-c.box.cx);
    if(ordered.length!==4)return taskResult("review","Для ответа нужны четыре круга. Не удалось уверенно выделить ровно четыре круглых контура.",.3);
    const first=ordered[0].box,third=ordered[2].box;
    const crossed=strokes.some(s=>isCrossingStroke(s,first));
    const underlined=underlineBelow(strokes,third);
    if(crossed&&underlined)return taskResult("correct","Обнаружены четыре круга, пересекающий штрих в первом и горизонтальный штрих под третьим.",.76);
    if(!crossed&&!underlined)return taskResult("wrong","Четыре круга обнаружены, но не найдены оба требуемых обозначения: зачёркивание первого и подчёркивание третьего.",.72);
    return taskResult("review","Четыре круга найдены, но одно из обозначений распознано неоднозначно.",.42);
   }
   case 6:{
    const pairs=[];for(const t of triangles)for(const q of quads)if(intersects(t.box,q.box,.015)&&contourCrosses(t,q))pairs.push([t,q]);
    if(pairs.length)return taskResult("correct","Обнаружены замкнутые треугольный и четырёхугольный контуры, их области пересекаются.",.72);
    if(triangles.length&&quads.length)return taskResult("wrong","Треугольник и четырёхугольник обнаружены, но их области не пересекаются.",.7);
    return taskResult("review","Не удалось уверенно распознать одновременно треугольник и квадрат; проверьте рисунок.",.25);
   }
   case 7:{
    const arrows=strokes.filter(isArrow);
    return arrows.length>=3?taskResult("review","Обнаружены как минимум три штриха, похожих на стрелки. Нужно дополнительно проверить слово «мел» и направления стрелок: вниз под «м» и «л», влево под «е».",.48):taskResult("review","Ожидается слово «мел» и три стрелки. Написание букв и точное положение стрелок требуют визуальной проверки.",.15);
   }
   case 9:{
    const rect=quads.some(s=>s.box&&Math.abs(s.box.w/s.box.h-1)>.12);
    const diamond=quads.some(s=>s.box&&Math.abs(s.box.w/s.box.h-1)<.35&&s.corners>=3);
    if(!quads.length)return taskResult("wrong","Не обнаружены замкнутые четырёхугольные контуры; ожидаются прямоугольник и ромб.",.72);
    if(rect&&diamond)return taskResult("review","Геометрия прямоугольника и ромба обнаружена. Цифры 7 и 3 и их расположение пока требуют отдельной визуальной проверки.",.58);
    return taskResult("review","Обнаружены не все ожидаемые фигуры. Проверьте прямоугольник с цифрой 7 и ромб с цифрой 3.",.3);
   }
   case 10:{
    const taps=strokes.filter(s=>pointsOf(s).length<=3&&length(pointsOf(s))<.07);
    if(taps.length===3){const q=taps.map(s=>pointsOf(s)[0]),area=Math.abs((q[1][0]-q[0][0])*(q[2][1]-q[0][1])-(q[2][0]-q[0][0])*(q[1][1]-q[0][1]));return area>.025?taskResult("correct","Обнаружены три отдельные точки, не лежащие на одной прямой.",.9):taskResult("wrong","Три точки расположены почти на одной прямой и не образуют треугольник.",.86);}
    return taskResult("review","Нельзя уверенно отделить три точки от коротких штрихов; проверьте рисунок.",.35);
   }
   case 11:return taskResult("review","Ожидается слово «ручка» с зачёркнутыми гласными «у» и «а». Требуется распознавание букв и проверка расположения зачёркиваний.",0);
   case 12:{
    const square=quads.find(s=>s.box&&Math.abs(s.box.w/s.box.h-1)<.35);
    const diagonalPairs=stats.diagonal.length>=2;
    const central=!!square&&stats.all.some(p=>Math.hypot(p[0]-square.box.cx,p[1]-square.box.cy)<.055);
    if(!square&&!diagonalPairs)return taskResult("wrong","Не обнаружены квадрат и две диагонали, которые должны пересекаться в центре.",.78);
    if(square&&diagonalPairs&&central)return taskResult("review","Квадрат, две диагонали и центральная отметка обнаружены. Букву в точке пересечения нужно сверить вручную.",.68);
    if(square&&diagonalPairs)return taskResult("review","Квадрат и диагонали обнаружены; проверьте наличие буквы точно в точке пересечения.",.48);
    return taskResult("review","Часть требуемой геометрии не распознана однозначно. Проверьте квадрат, обе диагонали и центральную букву.",.28);
   }
   case 13:{
    const digit=recognizeSimpleDigit(strokes);
    if(digit.digit==="1")return taskResult("correct",digit.reason,digit.confidence);
    if(digit.digit==="9")return taskResult("wrong","Распознана цифра 9, а ожидается 1. "+digit.reason,digit.confidence);
    return taskResult("review","Ожидается цифра 1. "+digit.reason,digit.confidence);
   }
   case 14:{
    const nested=triangles.some(t=>rounds.some(r=>r.box.minX>t.box.minX+.018&&r.box.maxX<t.box.maxX-.018&&r.box.minY>t.box.minY+.018&&r.box.maxY<t.box.maxY-.018));
    if(nested)return taskResult("correct","Обнаружены замкнутый треугольный контур и округлый контур внутри него.",.78);
    if(triangles.length&&rounds.length)return taskResult("wrong","Треугольник и окружность обнаружены, но окружность не находится внутри треугольника.",.72);
    return taskResult("review","Не удалось надёжно выделить треугольник и окружность внутри него.",.25);
   }
   case 15:return taskResult("review","Ожидается число 82365 с зачёркнутыми цифрами 3 и 5. Без распознавания цифр нельзя проверить ни число, ни выбранные нечётные цифры.",0);
   case 16:{
    const check=strokes.some(s=>{const q=pointsOf(s);if(q.length<3)return false;let maxY=-Infinity,idx=-1;for(let i=0;i<q.length;i++)if(q[i][1]>maxY){maxY=q[i][1];idx=i;}if(idx<1||idx>=q.length-1)return false;return q[idx][0]-q[0][0]>.035&&q[q.length-1][0]-q[idx][0]>.035&&q[idx][1]-q[0][1]>.025&&q[idx][1]-q[q.length-1][1]>.025;});
    return check?taskResult("correct","Обнаружен штрих с нижней точкой и подъёмом вправо — характерная форма галочки.",.78):taskResult("review","Ожидается галочка для верного утверждения «54 делится на 9». Форму отметки не удалось распознать достаточно уверенно.",.28);
   }
   case 17:{
    const digit=recognizeSimpleDigit(strokes);
    if(digit.digit==="9")return taskResult("correct","Ожидается цифра 9. "+digit.reason,digit.confidence);
    if(digit.digit==="1")return taskResult("wrong","Распознана цифра 1, а ожидается 9. "+digit.reason,digit.confidence);
    return taskResult("review","Ожидается цифра 9. "+digit.reason,digit.confidence);
   }
   case 18:{
    if(strokes.length===1&&stats.segs.length>=1&&b&&b.w>.16&&b.h<.12&&b.w>Math.max(.001,b.h)*2.7&&stats.segs.every(s=>Math.abs(s.angle)<.22||Math.abs(Math.abs(s.angle)-Math.PI)<.22))return taskResult("correct","Обнаружен один короткий почти горизонтальный штрих — тире.",.84);
    return taskResult("review","Ожидается тире. Рисунок содержит несколько штрихов или не выглядит достаточно прямым и горизонтальным.",.25);
   }
   case 19:{
    const hasCircle=rounds.length>=1,hasTriangle=triangles.length>=1,hasSquare=quads.some(s=>s.box&&Math.abs(s.box.w/s.box.h-1)<.35);
    if(!hasCircle&&!hasTriangle&&!hasSquare)return taskResult("wrong","Не обнаружены три требуемые замкнутые фигуры: квадрат, круг и треугольник.",.72);
    return hasCircle&&hasTriangle&&hasSquare?taskResult("review","Все три фигуры обнаружены. Нужно вручную проверить, что внутри них стоят именно М в квадрате, К в круге и О в треугольнике.",.58):taskResult("review","Обнаружена только часть требуемых фигур. Проверьте наличие квадрата, круга и треугольника, а также букв внутри них.",.3);
   }
   case 20:return taskResult("review","Ожидается слово «салют» с обведёнными буквами «с», «л» и «т». Для автоматического подтверждения нужно распознать все пять букв, установить границы каждой буквы и проверить, что обводки относятся именно к «с», «л» и «т», не захватывая соседние символы. Пока это не подтверждено надёжным OCR, ответ остаётся на проверке психолога.",0);
   default:return taskResult("review","Для этого задания пока нет надёжного локального правила проверки.",0);
  }
 }
 function analyze(answer,timing){
  const cells=Array.isArray(answer?.cells)?answer.cells:[];
  const taskCells={1:0,2:1,3:3,4:4,5:5,6:6,7:7,8:9,9:11,10:12,11:14,12:16,13:17,14:19,15:20,16:21,17:18,18:22,19:23,20:24};
  const details={};
  for(const [task,index] of Object.entries(taskCells))details[task]=analyzeCell(Number(task),cells[index]||{strokes:[]},timing||{});
  const values=Object.values(details);
  return {version:"local-geometry-4",engine:"Локальный анализ штрихов и геометрии (без внешних сервисов)",analyzed_at:new Date().toISOString(),grades:Object.fromEntries(Object.entries(details).map(([k,v])=>[k,v.status])),details,summary:{correct:values.filter(x=>x.status==="correct").length,wrong:values.filter(x=>x.status==="wrong").length,review:values.filter(x=>x.status==="review").length,total:values.length}};
 }
 global.PsyspaceIntellectualLabilityProcessor={analyze};
})(window);
