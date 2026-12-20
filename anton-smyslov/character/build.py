import bpy, math, os
from mathutils import Vector
bpy.ops.object.select_all(action='SELECT')
bpy.ops.object.delete(use_global=False)
def mat(n,c):
 m=bpy.data.materials.new(n);m.diffuse_color=(*c,1);return m
skin=mat('Skin',(.65,.39,.25));shirt=mat('Blue shirt',(.025,.16,.48));pants=mat('Khaki',(.48,.36,.21));black=mat('Leather',(.025,.022,.02));hair=mat('Brown hair',(.065,.035,.018));white=mat('Eye white',(.9,.86,.8));iris=mat('Brown iris',(.19,.08,.035));lip=mat('Lip',(.44,.19,.15))
parts=[]
def ell(n,p,s,m,b):
 bpy.ops.mesh.primitive_uv_sphere_add(segments=48,ring_count=32,location=p)
 o=bpy.context.object;o.name=n;o.scale=s;bpy.ops.object.transform_apply(location=False,rotation=False,scale=True);o.data.materials.append(m)
 for f in o.data.polygons:f.use_smooth=True
 parts.append((o,b));return o
def limb(n,a,z,r,m,b):
 a,z=Vector(a),Vector(z);o=ell(n,(a+z)/2,(r,r,(z-a).length/2+r*.45),m,b);o.rotation_euler=(z-a).to_track_quat('Z','Y').to_euler();return o
ell('Torso',(0,0,1.27),(.245,.135,.32),shirt,'spine')
ell('Pelvis',(0,0,.98),(.19,.12,.15),pants,'hips')
ell('Neck',(0,0,1.57),(.073,.073,.12),skin,'head')
head=ell('Face',(0,-.015,1.77),(.137,.115,.18),skin,'head')
ell('Hair cap',(0,.016,1.86),(.144,.116,.112),hair,'head')
for i in range(9):
 o=ell('Swept hair '+str(i),(-.09+i*.022,-.025,1.943-abs(i-4)*.005),(.035,.09,.028),hair,'head');o.rotation_euler.z=-.35
for side in [-1,1]:
 x=side*.056
 ell('Ear',(side*.139,-.004,1.77),(.024,.033,.052),skin,'head')
 ell('Eye',(x,-.115,1.8),(.037,.022,.023),white,'head')
 ell('Iris',(x,-.134,1.8),(.014,.007,.015),iris,'head')
 ell('Pupil',(x,-.14,1.8),(.007,.004,.009),black,'head')
 ell('Brow',(x,-.117,1.838),(.039,.012,.008),hair,'head')
 suffix='.L' if side==1 else '.R'
 shoulder=(side*.21,0,1.48);elbow=(side*.32,0,1.18);wrist=(side*.35,-.015,.92)
 limb('Sleeve',shoulder,elbow,.074,shirt,'upper_arm'+suffix)
 limb('Forearm sleeve',elbow,wrist,.055,shirt,'forearm'+suffix)
 ell('Hand',(side*.35,-.015,.86),(.047,.031,.083),skin,'hand'+suffix)
 hip=(side*.095,0,.98);knee=(side*.105,0,.53);ankle=(side*.11,0,.12)
 limb('Thigh',hip,knee,.092,pants,'thigh'+suffix)
 limb('Shin',knee,ankle,.067,pants,'shin'+suffix)
 ell('Shoe',(side*.11,-.055,.065),(.078,.145,.06),black,'foot'+suffix)
ell('Nose',(0,-.127,1.765),(.026,.034,.045),skin,'head')
mouth=ell('Mouth',(0,-.119,1.705),(.047,.012,.009),lip,'head')
mouth.shape_key_add(name='Basis');key=mouth.shape_key_add(name='JawOpen')
for v in key.data:v.co.z*=3
ell('Belt',(0,0,1.015),(.192,.123,.025),black,'hips')
for i in range(5):ell('Button',(0,-.137,1.13+i*.08),(.008,.006,.008),white,'spine')
bpy.ops.object.armature_add(location=(0,0,0));rig=bpy.context.object;rig.name='Anton_Rig'
bpy.ops.object.mode_set(mode='EDIT');bones=rig.data.edit_bones;bones.remove(bones[0])
def bone(n,h,t,p=None):
 q=bones.new(n);q.head=h;q.tail=t
 if p:q.parent=bones[p]
bone('hips',(0,0,.9),(0,0,1.05));bone('spine',(0,0,1.05),(0,0,1.5),'hips');bone('head',(0,0,1.5),(0,0,1.95),'spine')
for side,s in [(1,'.L'),(-1,'.R')]:
 bone('upper_arm'+s,(side*.21,0,1.48),(side*.32,0,1.18),'spine');bone('forearm'+s,(side*.32,0,1.18),(side*.35,-.015,.92),'upper_arm'+s);bone('hand'+s,(side*.35,-.015,.92),(side*.35,-.015,.8),'forearm'+s)
 bone('thigh'+s,(side*.095,0,.98),(side*.105,0,.53),'hips');bone('shin'+s,(side*.105,0,.53),(side*.11,0,.12),'thigh'+s);bone('foot'+s,(side*.11,0,.12),(side*.11,-.14,.06),'shin'+s)
bpy.ops.object.mode_set(mode='OBJECT')
for o,b in parts:
 g=o.vertex_groups.new(name=b);g.add(list(range(len(o.data.vertices))),1,'REPLACE');mod=o.modifiers.new('Rig','ARMATURE');mod.object=rig;o.parent=rig
os.makedirs('out',exist_ok=True)
bpy.ops.wm.save_as_mainfile(filepath=os.path.abspath('out/anton.blend'))
bpy.ops.export_scene.gltf(filepath=os.path.abspath('out/anton.glb'),export_format='GLB')
