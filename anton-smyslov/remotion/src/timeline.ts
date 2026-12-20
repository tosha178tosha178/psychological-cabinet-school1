export const FPS=30;
export const scenes=[
{start:0,end:120,caption:'Иногда кажется, что я работаю не психологом, а принтером…',emotion:'tired',camera:[0,1.8,5]},
{start:120,end:240,caption:'Кстати, я Антон Смысло́в.',emotion:'friendly',camera:[0,1.9,4.2]},
{start:240,end:390,caption:'И я знаю, как вернуть психологам время на психологию!',emotion:'presenting',camera:[0.8,1.8,5]},
{start:390,end:450,caption:'Цифровая психологическая служба',emotion:'friendly',camera:[0,1.8,5]}
] as const;
export const sceneAt=(frame:number)=>scenes.find(s=>frame>=s.start&&frame<s.end)??scenes[3];
