import bpy, math, os
from mathutils import Vector
bpy.ops.object.select_all(action='SELECT')
bpy.ops.object.delete(use_global=False)
def mat(n,c):
 m=bpy.data.materials.new(n);m.diffuse_color=(*c,1);m.use_nodes=True;bs=m.node_tree.nodes.get('Principled BSDF');bs.inputs['Base Color'].default_value=(*c,1);bs.inputs['Roughness'].default_value=.48 if n=='Skin' else .65;return m
skin=mat('Skin',(.65,.39,.25));shirt=mat('Blue shirt',(.025,.16,.48));pants=mat('Khaki',(.48,.36,.21));black=mat('Leather',(.025,.022,.02));hair=mat('Brown hair',(.065,.035,.018));white=mat('Eye white',(.9,.86,.8));iris=mat('Brown iris',(.19,.08,.035));lip=mat('Lip',(.44,.19,.15))
parts=[]
def ell(n,p,s,m,b):
 bpy.ops.mesh.primitive_uv_sphere_add(segments=48,ring_count=32,location=p)
 o=bpy.context.object;o.name=n;o.scale=s;bpy.ops.object.transform_apply(location=False,rotation=False,scale=True);o.data.materials.append(m)
 for f in o.data.polygons:f.use_smooth=True
 parts.append((o,b));return o
def limb(n,a,z,r,m,b):
 a,z=Vector(a),Vector(z);o=ell(n,(a+z)/2,(r,r,(z-a).length/2+r*.45),m,b);o.rotation_euler=(z-a).to_track_quat('Z','Y').to_euler();return o
def rings(n,rows,m,b):
 N=64;vs=[];faces=[]
 for z,x,y,rx,ry in rows:
  for i in range(N):
   a=2*math.pi*i/N;vs.append((x+rx*math.cos(a),y+ry*math.sin(a),z))
 for j in range(len(rows)-1):
  for i in range(N):faces.append((j*N+i,j*N+(i+1)%N,(j+1)*N+(i+1)%N,(j+1)*N+i))
 faces.extend([tuple(reversed(range(N))),tuple((len(rows)-1)*N+i for i in range(N))])
 me=bpy.data.meshes.new(n);me.from_pydata(vs,[],faces);me.update();o=bpy.data.objects.new(n,me);bpy.context.collection.objects.link(o);me.materials.append(m)
 for q in me.polygons:q.use_smooth=True
 sub=o.modifiers.new('Smooth tailoring','SUBSURF');sub.levels=2;sub.render_levels=2
 parts.append((o,b));return o
rings('Tailored shirt',[(1.015,0,0,.17,.105),(1.04,0,0,.18,.115),(1.16,0,0,.19,.12),(1.32,0,0,.215,.13),(1.44,0,0,.235,.12),(1.49,0,0,.22,.105),(1.54,0,0,.085,.075)],shirt,'spine')
rings('Trouser waist',[(.88,0,0,.155,.095),(.94,0,0,.19,.12),(1.01,0,0,.18,.115),(1.035,0,0,.18,.11)],pants,'hips')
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
 rings('Continuous sleeve'+suffix,[(.92,side*.35,-.015,.043,.045),(.95,side*.35,-.015,.05,.05),(1.08,side*.335,0,.055,.057),(1.18,side*.32,0,.062,.064),(1.32,side*.27,0,.073,.075),(1.44,side*.23,0,.08,.08),(1.49,side*.21,0,.055,.06)],shirt,'upper_arm'+suffix)
 ell('Palm',(side*.35,-.015,.87),(.037,.024,.052),skin,'hand'+suffix)
 for j in range(4):
  ell('Finger',(side*.35+(j-1.5)*.017,-.018,.805+abs(j-1.5)*.006),(.009,.013,.043),skin,'hand'+suffix)
 ell('Thumb',(side*.35-side*.038,-.035,.85),(.014,.017,.035),skin,'hand'+suffix)
 hip=(side*.095,0,.98);knee=(side*.105,0,.53);ankle=(side*.11,0,.12)
 rings('Continuous trouser leg'+suffix,[(.115,side*.11,0,.061,.065),(.15,side*.11,0,.065,.07),(.35,side*.11,0,.07,.075),(.53,side*.105,0,.075,.08),(.7,side*.10,0,.087,.09),(.88,side*.095,0,.095,.105),(.97,side*.095,0,.092,.11)],pants,'thigh'+suffix)
 ell('Shoe',(side*.11,-.055,.065),(.078,.145,.06),black,'foot'+suffix)
ell('Nose',(0,-.127,1.765),(.026,.034,.045),skin,'head')
mouth=ell('Mouth',(0,-.119,1.705),(.047,.012,.009),lip,'head')
mouth.shape_key_add(name='Basis');key=mouth.shape_key_add(name='JawOpen')
for v in key.data:v.co.z*=3
rings('Belt',[(1.008,0,0,.184,.119),(1.013,0,0,.184,.119),(1.035,0,0,.184,.119),(1.04,0,0,.184,.119)],black,'hips')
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
 if o.name.startswith(('Continuous sleeve','Continuous trouser')):
  sleeve=o.name.startswith('Continuous sleeve');other=b.replace('upper_arm','forearm') if sleeve else b.replace('thigh','shin');g=o.vertex_groups.new(name=b);h=o.vertex_groups.new(name=other)
  for v in o.data.vertices:
   w=max(0,min(1,(v.co.z-(1.10 if sleeve else .45))/.16));g.add([v.index],w,'REPLACE');h.add([v.index],1-w,'REPLACE')
 else:
  g=o.vertex_groups.new(name=b);g.add(list(range(len(o.data.vertices))),1,'REPLACE')
 mod=o.modifiers.new('Rig','ARMATURE');mod.object=rig;o.parent=rig
os.makedirs('out',exist_ok=True)
bpy.ops.wm.save_as_mainfile(filepath=os.path.abspath('out/anton.blend'))
bpy.ops.export_scene.gltf(filepath=os.path.abspath('out/anton.glb'),export_format='GLB')

# Four-angle review images, separate from exported asset.
sc=bpy.context.scene
sc.render.engine='BLENDER_EEVEE'
sc.render.resolution_x=540;sc.render.resolution_y=900;sc.render.resolution_percentage=100
sc.world.color=(.35,.35,.35)
for loc,power,size in [((3,-4,5),550,4),((-3,-2,3),350,3),((0,3,4),450,3)]:
 bpy.ops.object.light_add(type='AREA',location=loc);o=bpy.context.object;o.data.energy=power;o.data.shape='DISK';o.data.size=size;o.rotation_euler=(Vector((0,0,1))-o.location).to_track_quat('-Z','Y').to_euler()
bpy.ops.object.camera_add();cam=bpy.context.object;sc.camera=cam;cam.data.type='ORTHO';cam.data.ortho_scale=2.2
for name,a in [('front',0),('three-quarter',45),('side',90),('back',180)]:
 a=math.radians(a);cam.location=(3*math.sin(a),-3*math.cos(a),1.05);cam.rotation_euler=(Vector((0,0,1))-cam.location).to_track_quat('-Z','Y').to_euler();sc.render.filepath=os.path.abspath('out/'+name+'.png');bpy.ops.render.render(write_still=True)
