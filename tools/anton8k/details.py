"""Model removable, real-scale garment details only. Local frames use mm."""
import sys, bpy, bmesh, math
from pathlib import Path
from math import sin,cos,pi,tau
from mathutils import Vector, Matrix
from mathutils.bvhtree import BVHTree
args=sys.argv[sys.argv.index('--')+1:]
bpy.ops.wm.read_factory_settings(use_empty=True)
bpy.ops.import_scene.gltf(filepath=str(Path(args[0]).resolve()),merge_vertices=False,import_shading='NORMALS')
actor=next(o for o in bpy.context.scene.objects if o.type=='MESH')
tree=BVHTree.FromObject(actor,bpy.context.evaluated_depsgraph_get())
def hit(x,z):
    p,n,face,distance=tree.ray_cast(Vector((x,-450,z))*.001,Vector((0,1,0)))
    if p is None:raise ValueError((x,z))
    return -p.y*1000
def frame(origin,x,y):
    a=Vector(x).normalized();c=a.cross(Vector(y)).normalized();b=c.cross(a)
    M=Matrix((a,b,c)).transposed().to_4x4()
    M.translation=Vector(origin)
    return M
def mat(name,rgb,metal,rough):
    m=bpy.data.materials.new(name);m.use_nodes=True
    v=m.node_tree.nodes.get('Principled BSDF').inputs
    v['Base Color'].default_value=(*rgb,1);v['Metallic'].default_value=metal;v['Roughness'].default_value=rough
    m.diffuse_color=(*rgb,1);return m
shell=mat("Buttons • pearl",(.82,.83,.785),.075,.295)
thread=mat("Button thread • steel blue",(.045,.109,.232),0,.76)
steel=mat("Brushed nickel",(.534,.54,.546),.92,.293)
rim=mat("Polished steel",(.70,.707,.72),.96,.204)
gun=mat("Gunmetal",(.052,.049,.048),.72,.35)
dial=mat("Enamel dial",(.006,.010,.017),.07,.46)
index=mat("Watch • markings",(.64,.69,.66),.22,.32)
second=mat("Watch • second hand",(.43,.11,.053),.48,.27)
allparts=[]
def item(name,verts,faces,material,bevel=0,flat=False):
    me=bpy.data.meshes.new(name);me.from_pydata(verts,[],faces);me.update()
    o=bpy.data.objects.new(name,me);bpy.context.collection.objects.link(o)
    o.data.materials.append(material)
    for p in me.polygons:p.use_smooth=not flat
    if bevel:
        b=o.modifiers.new("Edge roll",'BEVEL');b.width=bevel;b.segments=4;b.limit_method='ANGLE';b.harden_normals=True
        o.modifiers.new('Weighted normals','WEIGHTED_NORMAL')
    allparts.append(o);return o
def lathe(name,profile,m,n=72,off=(0,0,0)):
    # profiles start on the bottom and proceed outward, then return inward
    pts=[Vector((r*cos(t*tau/n),r*sin(t*tau/n),z))+Vector(off) for r,z in profile for t in range(n)]
    faces=[(i*n+t,i*n+(t+1)%n,(i+1)*n+(t+1)%n,(i+1)*n+t) for i in range(len(profile)-1) for t in range(n)]
    faces += [tuple(reversed(range(n))),tuple(range(len(pts)-n,len(pts)))]
    ob=item(name,pts,faces,m)
    for i in [-1,-2]:ob.data.polygons[i].use_smooth=False
    return ob
def disc(name,r,z,h,m,b=.045,n=64,off=(0,0,0)):
    return lathe(name,[(r-b,z),(r,z+b),(r,z+h-b),(r-b,z+h)],m,n,off)
def box(name,center,dims,m,bev=0,angle=0):
    D=Matrix.Rotation(angle,3,'Z')
    pts=[Vector(center)+D@Vector(((i*2-1)*dims[0]/2,(j*2-1)*dims[1]/2,(k*2-1)*dims[2]/2)) for k in range(2) for j in range(2) for i in range(2)]
    return item(name,pts,[(2,3,1,0),(4,5,7,6),(0,1,5,4),(1,3,7,5),(3,2,6,7),(2,0,4,6)],m,bev,True)
def piping(name,points,r,m,n=10):
    pts=[];faces=[]
    for i,v in enumerate(points):
        tangent=(Vector(points[min(i+1,len(points)-1)])-Vector(points[max(i-1,0)])).normalized()
        if i==0:normal=tangent.orthogonal()
        binormal=tangent.cross(normal).normalized();normal=binormal.cross(tangent).normalized()
        for k in range(n):
            angle=k*tau/n
            pts.append(Vector(v)+(cos(angle)*normal+sin(angle)*binormal)*r)
            p=i*n+k;q=i*n+(k+1)%n
            if i:faces.append((p-n,q-n,q,p))
    faces.extend([tuple(reversed(range(n))),tuple(range(len(pts)-n,len(pts)))])
    return item(name,pts,faces,m)
def apply(o,md):
    bpy.context.view_layer.objects.active=o;bpy.ops.object.modifier_apply(modifier=md.name)
def finish(group,M):
    bpy.ops.object.select_all(action='DESELECT')
    for o in allparts:
        for md in list(o.modifiers):apply(o,md)
        o.data.transform(Matrix.Scale(.001,4)@M)
        o.select_set(True)
    bpy.context.view_layer.objects.active=allparts[0]
    bpy.ops.object.join()
    active=bpy.context.object;active.name=group;active.data.name=group
    allparts.clear()
def button(x,z,radius,number):
    slope=(hit(x,z+7)-hit(x,z-7))/14
    roll=(hit(x+6,z)-hit(x-6,z))/12
    depth=hit(x,z)
    M=frame((x,-depth,z),(1,-roll,0),(0,-slope,1))
    M=M@Matrix.Rotation((.82,-.38,.29,.94,-.77,.5)[number-1],4,'Z')
    print('Button',number,x,z,depth,slope,roll)
    # The underside enters the original shallow raised fabric by 0.65 mm.
    r=radius
    o=lathe('Pearl',[(r-1.6,-.65),(r-.92,-.45),(r-.28,-.05),(r,.56),(r,1.34),(r-.21,1.87),
        (r-.63,2.18),(r-1.16,2.23),(r-1.72,2.08),(r-2,1.81),(r-2.25,1.37),(r-2.63,1.2),(r-3.1,1.16),(3.8,1.16)],shell)
    for dx in [-1.97,1.97]:
        bpy.ops.mesh.primitive_cylinder_add(vertices=32,radius=.93,depth=7,location=(dx,0,0))
        cutter=bpy.context.object
        md=o.modifiers.new('Thread hole','BOOLEAN');md.operation='DIFFERENCE';md.solver='EXACT';md.object=cutter
        apply(o,md);bpy.data.objects.remove(cutter,do_unlink=True)
    b=o.modifiers.new("Thread hole bevel",'BEVEL');b.width=.115;b.segments=3;b.limit_method='ANGLE';b.angle_limit=.89
    for k in range(3):
        q=[]
        for t in range(19):
            u=t*pi/18
            q.append((1.97*cos(u),.42*(k-1)+.09*sin(u*3+k),.44+1.32*pow(sin(u),.53)+.09*k))
        piping("Thread",q,.236,thread)
    finish("Placket • %02d"%number,M)
for j,(x,z,r) in enumerate([(.6,559.3,8.48),(1.6,493.9,9.12),(1.6,417.1,9.42),(1.6,332.7,8.71),(2.1,249.1,8.79),(2.2,160.9,8.65)]):
    button(x,z,r,j+1)
# A brushed, open-side rectangular buckle, following the original leather tongue.
def buckle():
    def depth(x,y):return 102.3+.088*(x-6)-.0047*(x-6)**2+.086*(y-76)
    route=[(30,57.65),(-13.9,57.65)]
    for k in range(1,13):
        t=-pi/2-k*pi/24
        route.append((-13.9+5.25*cos(t),62.9+5.25*sin(t)))
    route.append((-19.15,89.65))
    for k in range(1,13):
        t=pi-k*pi/24
        route.append((-13.9+5.25*cos(t),89.65+5.25*sin(t)))
    route.append((30,94.9))
    samples=[]
    for a,b in zip(route,route[1:]):
        n=1+int(math.dist(a,b)/2)
        for k in range(n):
            x,y=[i+(j-i)*k/n for i,j in zip(a,b)]
            samples.append((x,y,depth(x,y)))
    samples.append((30,94.9,depth(30,94.9)))
    piping('Buckle frame',samples,2.27,steel,16)
    piping('Tongue',[(-19.1,76,98),(-17,76,100.3),(-14,76,101.2),(-10,76,102.2),(-7,76,102.6),(-5,76,102.56),(-3.5,76,101.7),(-2.2,76,99.2)],1.5,rim,14)
    for x in (-5,-40,-74):
        z=hit(x,76)
        disc("Eyelet",2.0,z-.9,1.3,gun,.23,28,(x,76,0))
    finish('Belt • buckle',frame((0,0,0),(1,0,0),(0,0,1)))
buckle()
def watch():
    # Match the existing case footprint and tilt. Steel edge, dial, indices and hands.
    box('Case',(0,0,1.9),(38,37,5.75),steel,2.78)
    disc('Bezel',18,3.8,1.83,rim,.61,112)
    disc('Gasket',16.65,5.46,.32,gun,.11,112)
    disc('Face',15.84,5.73,.19,dial,.065,112)
    for i in range(60):
        a=i*tau/60;big=i%5==0
        radius=13.59 if big else 14.19
        box('Index',(radius*cos(a),radius*sin(a),6.004),(2.02 if big else .64,.58 if big else .21,.19),index if big else steel,.045,a)
    for a,length,width,depth,material in ((2.54,8.7,1.13,6.31,index),(.55,11.8,.85,6.61,index),(-1.28,12.42,.25,6.86,second)):
        box('Hand',((length-2)*cos(a)*.5,(length-2)*sin(a)*.5,depth),(length+2,width,.21),material,.07,a)
    disc('Centre',1.05,5.99,1.13,rim,.15,36)
    disc('Pin',.45,7.11,.16,gun,.04,24)
    box('Crown',(19.5,0,2.1),(2.6,5.15,3.95),rim,.86)
    finish('Watch • dial',frame((729.1,66.4,499.6),(1,-.078,-.098),(.078,1,.083)))
watch()
bpy.ops.object.select_all(action='DESELECT')
for o in bpy.context.scene.objects:
    if o!=actor:o.select_set(True)
bpy.ops.export_scene.gltf(filepath=str(Path(args[1]).resolve()),export_format='GLB',use_selection=True,export_yup=True,export_animations=False,export_cameras=False,export_lights=False)
