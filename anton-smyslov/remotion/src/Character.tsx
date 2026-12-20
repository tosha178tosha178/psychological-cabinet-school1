import React,{useMemo,useLayoutEffect} from 'react';
import {useLoader} from '@react-three/fiber';
import {staticFile} from 'remotion';
import {GLTFLoader} from 'three/examples/jsm/loaders/GLTFLoader.js';
import {clone} from 'three/examples/jsm/utils/SkeletonUtils.js';
import {AnimationMixer,Box3,Vector3} from 'three';
export function Character({frame}:{frame:number}){
 const gltf=useLoader(GLTFLoader,staticFile('anton.glb'));
 const {model,mixer,duration}=useMemo(()=>{
  const model=clone(gltf.scene);
  const bounds=new Box3().setFromObject(model);
  const size=bounds.getSize(new Vector3());
  const scale=1.78/Math.max(size.y,.001);
  model.scale.multiplyScalar(scale);
  model.position.y=-bounds.min.y*scale;
  const mixer=new AnimationMixer(model);
  const clip=gltf.animations[0];
  if(clip)mixer.clipAction(clip).play();
  return {model,mixer,duration:clip?.duration||1};
 },[gltf]);
 useLayoutEffect(()=>{mixer.setTime((frame/30)%duration);},[frame,mixer,duration]);
 return <group><primitive object={model}/></group>;
}
