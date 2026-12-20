import React from 'react';
import {AbsoluteFill,useCurrentFrame,interpolate} from 'remotion';
import {ThreeCanvas} from '@remotion/three';
import {Character} from './Character';
import {Office} from './Office';
import {sceneAt} from './timeline';
export function Pilot(){const frame=useCurrentFrame();const scene=sceneAt(frame);const z=interpolate(frame,[0,120,240,390],[5,4.7,4.4,5],{extrapolateRight:'clamp'});
return <AbsoluteFill style={{backgroundColor:'#173c30',fontFamily:'Arial,sans-serif'}}>
<ThreeCanvas width={1080} height={1920} camera={{position:[0,1.35,z],fov:36}}><Office/><Character frame={frame}/></ThreeCanvas>
{frame<390?<div style={{position:'absolute',bottom:240,left:65,right:65,textAlign:'center',color:'white',fontSize:52,fontWeight:700,textShadow:'0 3px 12px #000'}}>{scene.caption}</div>:<AbsoluteFill style={{background:'#173c30',color:'white',alignItems:'center',justifyContent:'center',textAlign:'center',padding:70}}><div style={{fontSize:70,fontWeight:700}}>Цифровая психологическая служба</div><div style={{fontSize:40,marginTop:40}}>psysbor1.ru</div></AbsoluteFill>}
</AbsoluteFill>;}
