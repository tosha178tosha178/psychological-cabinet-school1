(function(global){
 "use strict";
 const EPS=1e-6;
 const clamp=(v,a,b)=>Math.max(a,Math.min(b,v));
 function strokesOf(cell){return Array.isArray(cell?.strokes)?cell.strokes.filter(s=>Array.isArray(s?.points)&&s.points.length):[];}
 function pointsOf(stroke){return stroke.points.map(p=>[clamp(Number(p?.[0])||0,0,1),clamp(Number(p?.[1])||0,0,1)]);}
 function length(points){let n=0;for(let i=1;i<points.length;i++)n+=Math.hypot(points[i][0]-points[i-1][0],points[i][1]-points[i-1][1]);return n;}
 function bbox(points){if(!points.length)return null;let minX=Infinity,maxX=-Infinity,minY=Infinity,maxY=-Infinity;for(const p of points){const x=p[0],y=p[1];if(x<minX)minX=x;if(x>maxX)maxX=x;if(y<minY)minY=y;if(y>maxY)maxY=y;}return {minX,maxX,minY,maxY,w:maxX-minX,h:maxY-minY};}
 function segment(a,b){const dx=b[0]-a[0],dy=b[1]-a[1],len=Math.hypot(dx,dy);return {a,b,len,angle:Math.atan2(dy,dx)};}
 function segments(strokes){const out=[];strokes.forEach(s=>{const p=pointsOf(s);for(let i=1;i<p.length;i++){const z=segment(p[i-1],p[i]);if(z.len>.012)out.push(z);}});return out;}
 function near(a,b,t=.12){return Math.hypot(a[0]-b[0],a[1]-b[1])<=t;}
 function closed(stroke){const p=pointsOf(stroke);return p.length>=6&&near(p[0],p[p.length-1],.16);}
 function shapeStats(strokes){
  const all=strokes.flatMap(pointsOf),box=bbox(all),segs=segments(strokes);
  const horizontal=segs.filter(s=>Math.abs(s.angle)<.22||Math.abs(Math.abs(s.angle)-Math.PI)<.22);
  const vertical=segs.filter(s=>Math.abs(Math.abs(s.angle)-Math.PI/2)<.22);
  const diagonal=segs.filter(s=>Math.abs(s.angle)>.35&&Math.abs(s.angle)<1.2||Math.abs(s.angle)>1.95&&Math.abs(s.angle)<2.8);
  return {all,box,segs,horizontal,vertical,diagonal};
 }
 function lineCoverage(list,axis){
  let maximum=0;for(const s of list){const value=axis==="x"?Math.abs(s.b[0]-s.a[0]):Math.abs(s.b[1]-s.a[1]);if(value>maximum)maximum=value;}return maximum;
 }
 function taskResult(status,reason,confidence){return {status,reason,confidence};}
 function resolveWeekday(timing){
  const supplied=String(timing?.weekday_name||"").trim().toLocaleLowerCase("ru-RU");
  if(["понедельник","вторник","среда","четверг","пятница","суббота","воскресенье"].includes(supplied))return supplied;
  const raw=timing?.started_at||timing?.date||timing?.startedAt;
  if(!raw)return "";
  const date=new Date(raw);
  if(!Number.isFinite(date.getTime()))return "";
  try{return new Intl.DateTimeFormat("ru-RU",{weekday:"long",timeZone:"Europe/Moscow"}).format(date).toLocaleLowerCase("ru-RU");}catch(_){return "";}
 }
 function looksLikeCyrillicGe(strokes,stats){
  const b=stats.box;if(!b||b.w<.12||b.h<.12)return false;
  const horizontal=stats.segs.filter(s=>Math.abs(s.angle)<.28||Math.abs(Math.abs(s.angle)-Math.PI)<.28);
  const vertical=stats.segs.filter(s=>Math.abs(Math.abs(s.angle)-Math.PI/2)<.28);
  const top=horizontal.some(h=>{
   const left=Math.min(h.a[0],h.b[0]),right=Math.max(h.a[0],h.b[0]);
   const y=(h.a[1]+h.b[1])/2;
   return right-left>=b.w*.55&&y<=b.minY+b.h*.3;
  });
  const down=vertical.some(v=>{
   const x=(v.a[0]+v.b[0])/2,upper=Math.min(v.a[1],v.b[1]),lower=Math.max(v.a[1],v.b[1]);
   return lower-upper>=b.h*.55&&x>=b.minX+b.w*.68&&upper<=b.minY+b.h*.38;
  });
  if(!top||!down)return false;
  const topRight=horizontal.some(h=>Math.max(h.a[0],h.b[0])>=b.maxX-b.w*.25&&Math.abs(h.a[1]-h.b[1])<=b.h*.2);
  const rightVertical=vertical.some(v=>(v.a[0]+v.b[0])/2>=b.maxX-b.w*.25);
  return topRight&&rightVertical;
 }
 function analyzeCell(task,cell,timing){
  const strokes=strokesOf(cell),stats=shapeStats(strokes),p=stats.all,b=stats.box;
  if(task===8){
   const weekday=resolveWeekday(timing);
   if(!weekday)return taskResult("review","Не удалось определить день недели по дате начала тестирования. Ячейка № 10 не оценивается автоматически.",0);
   if(!strokes.length){
    return weekday==="среда"
     ?taskResult("correct","Среда: ячейка оставлена пустой — это правильный ответ.",1)
     :taskResult("wrong","Тестирование проходило не в среду: в ячейке должна быть буква «Г», но она пустая.",1);
   }
   if(weekday==="среда")return taskResult("wrong","Среда: ячейка должна оставаться пустой, но в ней есть рисунок.",1);
   if(looksLikeCyrillicGe(strokes,stats))return taskResult("correct","Не среда: распознана характерная форма заглавной буквы «Г».",.82);
   return taskResult("review","Не среда: в ячейке должна быть буква «Г», но её написание не удалось надёжно распознать. Проверьте вручную.",.25);
  }
  if(!strokes.length)return taskResult("wrong","Ячейка пустая, а в этом задании требуется ответ.",1);
  if(task===4){
   const h=stats.horizontal.filter(s=>s.len>.22),v=stats.vertical.filter(s=>s.len>.22);
   const hCoverage=lineCoverage(h,"x"),vCoverage=lineCoverage(v,"y");
   if(h.length>=2&&v.length>=2&&hCoverage>.48&&vCoverage>.48)return taskResult("correct","Обнаружены две протяжённые горизонтальные и две вертикальные линии — структура сетки 3 × 3 присутствует.",.78);
   if(strokes.length<3)return taskResult("wrong","Недостаточно линий для прямоугольника, разделённого на 9 частей.",.9);
   return taskResult("review","Найдено недостаточно уверенных признаков сетки 3 × 3; требуется визуальная проверка.",.42);
  }
  if(task===10){
   const taps=strokes.filter(s=>pointsOf(s).length<=3&&length(pointsOf(s))<.07);
   if(taps.length===3){
    const q=taps.map(s=>pointsOf(s)[0]),area=Math.abs((q[1][0]-q[0][0])*(q[2][1]-q[0][1])-(q[2][0]-q[0][0])*(q[1][1]-q[0][1]));
    return area>.025?taskResult("correct","Обнаружены три отдельные точки, не лежащие на одной прямой.",.9):taskResult("wrong","Три точки расположены почти на одной прямой и не образуют треугольник.",.86);
   }
   return taskResult("review","Нельзя уверенно отделить три точки от коротких штрихов; проверьте рисунок.",.35);
  }
  if(task===14){
   const loops=strokes.filter(closed);
   const triangleShapes=loops.filter(s=>{
    const q=pointsOf(s),corners=[];
    for(let i=1;i<q.length-1;i++){const a=segment(q[i-1],q[i]),c=segment(q[i],q[i+1]);const turn=Math.abs(Math.atan2(Math.sin(c.angle-a.angle),Math.cos(c.angle-a.angle)));if(turn>.45)corners.push(q[i]);}
    return corners.length>=2&&corners.length<=5&&bbox(q)?.w>.18&&bbox(q)?.h>.18;
   });
   const roundShapes=loops.filter(s=>{const q=pointsOf(s),bb=bbox(q);if(!bb||bb.w<.08||bb.h<.08)return false;const ratio=bb.w/bb.h;return ratio>.62&&ratio<1.6&&q.length>=8;});
   const nested=triangleShapes.some(t=>roundShapes.some(r=>{const tb=bbox(pointsOf(t)),rb=bbox(pointsOf(r));return rb.minX>tb.minX+.025&&rb.maxX<tb.maxX-.025&&rb.minY>tb.minY+.025&&rb.maxY<tb.maxY-.025;}));
   if(nested)return taskResult("correct","Обнаружены замкнутый треугольный контур и округлый контур внутри него.",.72);
   if(loops.length>=2)return taskResult("review","Есть замкнутые фигуры, но треугольник и вложенный круг не подтверждены.",.4);
   return taskResult("review","Не удалось надёжно выделить треугольник и круг. Нужна визуальная проверка.",.25);
  }
  if(task===16){
   const check=strokes.some(s=>{
    const q=pointsOf(s);if(q.length<3)return false;
    let min=q[0][1],minIndex=0;for(let i=1;i<q.length;i++)if(q[i][1]>min){min=q[i][1];minIndex=i;}
    if(minIndex<1||minIndex>=q.length-1)return false;
    const left=q[minIndex][0]-q[0][0],right=q[q.length-1][0]-q[minIndex][0];
    return left>.035&&right>.035&&q[minIndex][1]-q[0][1]>.025&&q[minIndex][1]-q[q.length-1][1]>.025;
   });
   return check?taskResult("correct","Обнаружен двухчастный штрих с нижней точкой и подъёмом вправо — характерная форма галочки.",.74):taskResult("review","Форма галочки не распознана достаточно уверенно; проверьте вручную.",.3);
  }
  if(task===18){
   if(strokes.length===1&&stats.segs.length>=1&&b&&b.w>.16&&b.h<.12&&b.w>Math.max(.001,b.h)*2.7){
    const deviation=stats.segs.every(s=>Math.abs(s.angle)<.22||Math.abs(Math.abs(s.angle)-Math.PI)<.22);
    return deviation?taskResult("correct","Обнаружен один короткий почти горизонтальный штрих — тире.",.82):taskResult("review","Штрих не выглядит достаточно прямым и горизонтальным.",.4);
   }
   return taskResult("review","Ответ похож на рисунок или содержит несколько штрихов; проверьте, является ли он тире.",.25);
  }
  return taskResult("review","Для этого задания требуется распознавание рукописных букв, цифр или сложной комбинации символов. Локальный анализ не делает предположений.",0);
 }
 function analyze(answer,timing){
  const cells=Array.isArray(answer?.cells)?answer.cells:[];
  const taskCells={1:0,2:1,3:3,4:4,5:5,6:6,7:7,8:9,9:11,10:12,11:14,12:16,13:17,14:19,15:20,16:21,17:18,18:22,19:23,20:24};
  const results={};
  Object.keys(taskCells).forEach(key=>{results[key]=analyzeCell(Number(key),cells[taskCells[key]]||{strokes:[]},timing||{});});
  return {version:"local-geometry-2",engine:"Локальный геометрический анализ (без внешних сервисов)",analyzed_at:new Date().toISOString(),grades:Object.fromEntries(Object.entries(results).map(([k,v])=>[k,v.status])),details:results,summary:{correct:Object.values(results).filter(x=>x.status==="correct").length,wrong:Object.values(results).filter(x=>x.status==="wrong").length,review:Object.values(results).filter(x=>x.status==="review").length}};
 }
 global.PsyspaceIntellectualLabilityProcessor={analyze};
})(window);
