import React from 'react';
export function Office(){return <>
<mesh rotation={[-Math.PI/2,0,0]} position={[0,-.03,0]}><planeGeometry args={[20,20]}/><meshStandardMaterial color="#b6a58e"/></mesh>
<mesh position={[0,3,-2.8]}><boxGeometry args={[12,6,.2]}/><meshStandardMaterial color="#315b4c"/></mesh>
<group position={[-1.2,0,-.5]}><mesh position={[0,.8,0]}><boxGeometry args={[1.5,.12,.8]}/><meshStandardMaterial color="#8c6448"/></mesh>
{[-.6,.6].map(x=><mesh key={x} position={[x,.4,0]}><boxGeometry args={[.1,.8,.65]}/><meshStandardMaterial color="#79583f"/></mesh>)}
<mesh position={[0,.9,0]}><boxGeometry args={[.5,.05,.35]}/><meshStandardMaterial color="#333333"/></mesh>
<mesh position={[0,1.12,-.15]} rotation={[-.15,0,0]}><boxGeometry args={[.5,.4,.04]}/><meshStandardMaterial color="#394b46"/></mesh></group>
<ambientLight intensity={.9}/><directionalLight position={[3,5,4]} intensity={2}/><pointLight position={[-3,2,1]} intensity={15} color="#ffe1b4"/>
</>;}
