import React from 'react';
import {sceneAt} from './timeline';
export function Character({frame}:{frame:number}){
const s=sceneAt(frame);const t=frame/30;const wave=s.emotion==='presenting'?-.8+.15*Math.sin(t*5):-.12;
return <group position={[0,0,0]} rotation={[0,.05*Math.sin(t*2),0]}>
<mesh position={[0,1.15,0]}><boxGeometry args={[.65,.75,.35]}/><meshStandardMaterial color="#477da8"/></mesh>
<group position={[0,1.78,0]} rotation={[s.emotion==='tired'?.12:0,.08*Math.sin(t*2),0]}>
<mesh><sphereGeometry args={[.29,32,24]}/><meshStandardMaterial color="#e5b28d"/></mesh>
<mesh position={[0,.15,-.025]}><sphereGeometry args={[.27,32,24,0,Math.PI*2,0,Math.PI*.48]}/><meshStandardMaterial color="#594332"/></mesh>
{[-.1,.1].map(x=><mesh key={x} position={[x,.025,.265]}><sphereGeometry args={[.035,16,16]}/><meshStandardMaterial color="#493526"/></mesh>)}
<mesh position={[0,-.12,.265]} scale={[1,s.emotion==='tired'?.45:1,1]}><sphereGeometry args={[.045,16,16]}/><meshStandardMaterial color="#a45b50"/></mesh>
</group>
{[-1,1].map(side=><group key={side} position={[side*.38,1.43,0]} rotation={[0,0,side*(side===1?wave:-.12)]}><mesh position={[0,-.25,0]}><capsuleGeometry args={[.11,.38,4,12]}/><meshStandardMaterial color="#477da8"/></mesh><mesh position={[0,-.53,0]}><sphereGeometry args={[.11,16,16]}/><meshStandardMaterial color="#e5b28d"/></mesh></group>)}
{[-.17,.17].map(x=><group key={x} position={[x,.38,0]}><mesh><boxGeometry args={[.26,.72,.28]}/><meshStandardMaterial color="#c6b28c"/></mesh><mesh position={[0,-.32,.08]}><boxGeometry args={[.27,.15,.4]}/><meshStandardMaterial color="#242424"/></mesh></group>)}
</group>;
}
