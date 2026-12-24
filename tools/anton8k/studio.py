"""Blender -b --factory-startup --python-exit-code 1 -P studio.py -- input.glb output_dir [view names]"""
import bpy, math, sys, os, json
from pathlib import Path
from mathutils import Vector
args=sys.argv[sys.argv.index('--')+1:]
path=Path(args[0]).resolve()
out=Path(args[1]).resolve();out.mkdir(parents=True,exist_ok=True)
bpy.ops.wm.read_factory_settings(use_empty=True)
sc=bpy.context.scene
bpy.ops.import_scene.gltf(filepath=str(path),merge_vertices=False,import_shading='NORMALS')
actor=next(o for o in sc.objects if o.type=='MESH')
print('Anton',len(actor.data.polygons),actor.dimensions[:],actor.bound_box[0][:],flush=True)
actor.name="Anton • T-pose"
for m in actor.data.materials:
    m.name='Anton • calibrated PBR'
    for nd in m.node_tree.nodes:
        if nd.type=='TEX_IMAGE':
            print(nd.image.name,nd.image.size[:],nd.image.colorspace_settings.name,flush=True)
            if not nd.image.packed_file: nd.image.pack()
sc.render.engine='CYCLES'
sc.cycles.samples=int(os.getenv("SPP",56))
sc.cycles.seed=417
sc.cycles.use_denoising=False
sc.cycles.max_bounces=2;sc.cycles.diffuse_bounces=1;sc.cycles.glossy_bounces=1
sc.cycles.sample_clamp_indirect=3.0
sc.cycles.use_adaptive_sampling=True;sc.cycles.adaptive_threshold=.035
sc.cycles.adaptive_min_samples=12
sc.render.resolution_x=3840;sc.render.resolution_y=2160
sc.render.resolution_percentage=int(os.getenv("PCT",100))
sc.render.image_settings.file_format='PNG';sc.render.image_settings.color_mode='RGB'
sc.render.image_settings.color_depth='8';sc.render.image_settings.compression=18
sc.render.use_persistent_data=True
sc.view_settings.view_transform='AgX';sc.view_settings.look='AgX - Medium High Contrast'
sc.view_settings.exposure=-.44
world=sc.world=bpy.data.worlds.new('Studio • slate')
world.use_nodes=True
world.cycles.sampling_method='NONE'
sc.cycles.use_light_tree=False
nt=world.node_tree;nodes=nt.nodes;conn=nt.links.new
def node(typ,x,y):
    n=nodes.new('ShaderNode'+typ);n.location=(x,y);return n
bg=nodes.get("Background")
bg.inputs[0].default_value=(.78,.84,1,1);bg.inputs[1].default_value=.38
mix=node("MixShader",480,0);conn(node('LightPath',180,410).outputs[0],mix.inputs[0]);conn(bg.outputs[0],mix.inputs[1])
back=node("Background",175,-210);conn(back.outputs[0],mix.inputs[2])
tc=node("TexCoord",-820,-250);sep=node("SeparateXYZ",-610,-250)
conn(tc.outputs['Window'],sep.inputs[0])
r=node('ValToRGB',-300,-250);r.color_ramp.elements[0].color=(.31,.385,.48,1);r.color_ramp.elements[1].color=(.034,.061,.10,1)
conn(sep.outputs[1],r.inputs[0]);conn(r.outputs[0],back.inputs[0])
wo=nodes.get('World Output');wo.location=(730,0);conn(mix.outputs[0],wo.inputs[0])
def aim(o,t):o.rotation_euler=(Vector(t)-o.location).to_track_quat('-Z','Y').to_euler()
def lamp(name,loc,at,w,h,p,c):
    data=bpy.data.lights.new(name,'AREA');data.energy=p;data.shape='DISK' if w==h else 'RECTANGLE';data.size=w
    if w!=h:data.size_y=h
    data.color=c
    o=bpy.data.objects.new(name,data);sc.collection.objects.link(o);o.location=loc;aim(o,at)
lamp('Softbox • key',(-1.22,-1.58,2.14),(0,0,.54),1.42,1.42,96,(1,.884,.78))
lamp('Silk • fill',(1.5,-1.6,1.12),(0,0,.30),1.95,2.15,59,(.75,.868,1))
lamp('Edge • warm',(1.02,.92,1.78),(0,0,.46),.68,1.46,93,(1,.803,.615))
lamp('Edge • cool',(-1.24,1.2,.8),(0,0,.22),.7,1.9,66,(.685,.8,1))
camd=bpy.data.cameras.new("Portrait 100 mm");camd.lens=100;camd.clip_start=.01
cam=bpy.data.objects.new('Camera',camd);sc.collection.objects.link(cam);sc.camera=cam
# focus X, Y, Z in Blender, field height at target, yaw and pitch in degrees
views={
'01-front':(0,-.015,.770,.393,0,1.5),
'02-profile':(0,.026,.770,.393,-90,1.5),
'03-quarter':(0,.002,.770,.393,40,1.5),
'04-back':(0,.022,.770,.393,180,1.5),
'05-eyes':(0,-.077,.758,.114,0,0),
'06-hair':(0,0,.868,.210,-24,18),
'07-collar':(0,-.034,.51,.33,8,9),
'08-body':(0,.01,0,2.11,0,0),
'09-waist':(0,-.078,.027,.29,5,8),
'10-watch':(.708,.025,.478,.176,0,69),
'11-shoes':(0,-.026,-.843,.37,25,20)}
def point(name):
    x,y,z,h,yaw,pitch=views[name]
    a,b=map(math.radians,(yaw,pitch));q=Vector((x,y,z))
    cam.location=q+Vector((math.sin(a)*math.cos(b),-math.cos(a)*math.cos(b),math.sin(b)))*h*16/9*camd.lens/camd.sensor_width
    aim(cam,q);bpy.context.view_layer.update()
if os.getenv("SAVE_BLEND"):
    point("01-front")
    sc.render.filepath="//renders/"
    bpy.ops.file.pack_all()
    bpy.ops.wm.save_as_mainfile(filepath=str(Path(os.environ["SAVE_BLEND"]).resolve()),compress=True)
for name in args[2:] or list(views)[:8]:
    point(name)
    sc.render.filepath=str(out/(name+'.png'))
    print('View',name,flush=True);bpy.ops.render.render(write_still=True)
