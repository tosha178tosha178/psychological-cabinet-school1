"""Generate Anton from his approved turnaround using Blender in background mode.
Authoring space: x relative to front centre, y from the top of the sheet,
z is horizontal position in the right-facing profile. All units are pixels.
Only the assembled, rigged 3D meshes are exported. No image planes.
"""
from pathlib import Path
import math
import sys
import bpy
import numpy as np
from mathutils import Vector

HERE = Path(__file__).resolve().parent
OUT = Path.cwd() / 'out'
OUT.mkdir(exist_ok=True)
bpy.ops.wm.read_factory_settings(use_empty=True)
scene = bpy.context.scene
scene.unit_settings.system = 'METRIC'
source = bpy.data.images.load(str(HERE/'turnaround.png'))
assert tuple(source.size) == (1536, 1024)
source.colorspace_settings.name = 'Non-Color'
pixels = np.empty(1536 * 1024 * 4, dtype='f')
source.pixels.foreach_get(pixels)
rgb = pixels.reshape(1024, 1536, 4)[::-1, :, :3]*255
sin,cos,pi=np.sin,np.cos,np.pi
clip=np.clip
SCALE=1.78/(984-22)
def world(x,y,z):
    return (x*SCALE, (930-z)*SCALE, (984-y)*SCALE)

def smooth(t,a=0,b=1):
    f=clip((t-a)/(b-a),0,1)
    return f*f*(3-2*f)

def bell(t,m,w):
    return np.exp(-((t-m)/w)**2)

def signed(x,p):
    return np.sign(x)*abs(x)**p

def lookup(t,knots):
    # Slope-limited cubic Hermite interpolation, shared by geometry and UVs.
    a=np.asarray(knots,dtype=float)
    k=a[:,0]
    h=np.diff(k)
    j=clip(np.searchsorted(k,t)-1,0,len(h)-1)
    u=clip((t-k[j])/h[j],0,1)
    out=[]
    for f in a[:,1:].T:
        d=np.diff(f)/h
        m=np.r_[d[0],(d[1:]+d[:-1])*0.5,d[-1]]
        m[1:-1]=np.where(d[1:]*d[:-1]<=0,0,np.sign(d[:-1])*np.minimum(abs(m[1:-1]),2*np.minimum(abs(d[1:]),abs(d[:-1]))))
        out.append(f[j]+(f[j+1]-f[j])*smooth(u)+h[j]*u*(1-u)*((1-u)*m[j]-u*m[j+1]))
    return out[0] if len(out)==1 else out

def sample(x,y):
    # Bilinear sample at pixel centres.
    x=clip(x-.5,0,1534.999)
    y=clip(y-.5,0,1022.999)
    i,j=x.astype('i'),y.astype('i')
    return mix(mix(rgb[j,i],rgb[j,i+1],x-i), mix(rgb[j+1,i],rgb[j+1,i+1],x-i),y-j)

def mix(a,b,t):
    f=np.asarray(t)[...,None]
    return a*(1-f)+b*f

def fill(c,col,v=1):
    return mix(c,np.array(col),v)

def cloth(c):
    # Stop skin and pale background from bleeding over the garment boundary.
    return fill(c,[44,79,157],1-smooth(c[...,2]-c[...,0],26,70)*(1-smooth(c[...,0],90,170)))

def skin(c):
    return fill(c,[221,152,112],1-smooth(c[...,0]-c[...,2],19,55))

def chino(c):
    return fill(c,[211,171,134],1-smooth(c[...,0]-c[...,2],18,40)*smooth(c[...,0],95,154))

def hair(c):
    return fill(c,[57,33,23],smooth(c[...,0],115,181))

def grid(n,m,centres=False):
    if centres:
        return np.meshgrid((np.arange(n)+.5)/n,(np.arange(m)+.5)/m)
    return np.meshgrid(np.linspace(0,1,n+1),np.linspace(0,1,m+1))

# Each patch has a parametric 3D surface and a colour field. Bake at higher
# density than the geometry. UV gutters keep the islands clean in mipmaps.
patches=[]
def patch(group,bone,n,m,fn,res=None,material='Tailoring',flip=False,wrap=True,cap=True):
    points=fn(*grid(n,m),False)
    xyz=np.stack(np.broadcast_arrays(*points),-1)
    assert xyz.shape==(m+1,n+1,3) and np.isfinite(xyz).all(),group
    tex=fn(*grid(*res,True),True) if res else None
    patches.append(dict(group=group,bone=bone,xyz=xyz,tex=tex,mat=material,flip=flip,wrap=wrap,cap=cap))

def ring(u):
    a=(u-.5)*2*pi
    return a,sin(a),cos(a)

def head_shape(u,v,paint):
    a,s,c=ring(u)
    y=22+152*v
    # y, half width, occiput, temple plane, foreface excluding nose.
    w,back,mid,front=lookup(y,[
        (22,2,928,931,935),(24,17,902,930,959),(30,33,884,927,976),
        (37,41,874,927,984),(45,46,868,928,987),(53,49.5,864,927,986),
        (58,50,862,924,983),(62,51,861,923,983),(69,51,860,920,986),
        (79,49.5,861,919,988),(90,47.5,863,918,989.5),(97,46,865,918,990),
        (104,44.5,868,918,986.8),(111,44,872,919,986.2),(119,43,878,921,988.2),
        (128,41,884,922,989.2),(135,39,891,924,989.6),(143,37.5,901,927,990),
        (150,35.8,913,932,988.5),(155,33,925,940,986.3),(160,28.5,936,950,987.3),
        (166,21,946,960,987),(171,13,955,968,984),(173,7,963,971,980),
        (174,.45,971,972,973)])
    x=w*s
    ax=abs(x)
    f=smooth(c,0,.7)
    depth=1-(ax/np.maximum(w,.1))**2
    z=mid+np.where(c>=0,(front-mid)*np.maximum(0,depth)**.43,(mid-back)*c)
    # Front planes of the face. Cheek pads, orbital rims, lid relief and jaw.
    face=smooth(y,50,85)*smooth(y,174,157)
    z+=f*face*(4.6*bell(ax,26,13)*bell(y,121,15)+3.6*bell(ax,22,14)*bell(y,95,5)
              -3.1*bell(ax,19,10)*bell(y,105,6.6)+2.4*bell(ax,19,7.6)*bell(y,106.3,3.8)
              -.95*bell(ax,17,3.3)*bell(y,142,6)+1.2*bell(ax,14,9)*bell(y,151,9)
              +1.4*bell(ax,0,13)*bell(y,163,6))
    # Nose bridge, tip, wings, columella and sculpted lips.
    ridge,width=lookup(y,[(88,0,8),(98,1.8,6),(104,3.9,5),(113,6.8,5.6),
        (120,8.8,6.5),(125,10.2,7.2),(128,10.4,7.1),(130,9.1,6.0),(132,5,4.6),
        (134,1.5,2.4),(137,0,2)])
    z+=f*(ridge*bell(x,0,width)+5*bell(ax,7,3.7)*bell(y,129,3.3)
          -.95*bell(ax,5.3,2)*bell(y,131.7,1.3)+.7*bell(ax,3,1.8)*bell(y,137,3))
    lip=y+2*(ax/19)**2-.5*bell(x,0,3)
    z+=f*bell(ax,0,13)*(1.65*bell(lip,143.5,2)-.7*bell(lip,145.6,.7)+2.55*bell(lip,148.4,2.4)-.4*bell(lip,152.6,1.7))
    # Continuous sculpted scalp. Broad swept waves and restrained secondary
    # strand relief follow the volume, never float above it as separate tubes.
    quiff=smooth(y,22,32)*smooth(y,70,53)
    swirl=.28*x+.27*(y-43)+.0045*(y-43)**2-.00105*(z-944)**2
    fine=.97*x+.78*(y-43)-.0027*(z-944)**2
    relief=quiff*(1.15*sin(swirl)+.55*sin(swirl*2.08+.7)+.30*sin(fine)+.10*sin(fine*2.1))
    # Natural asymmetry of the swept fringe, stronger on the character's right.
    lift=1.5*bell(x,-22,23)*bell(y,37,17)*smooth(c,.1,.8)
    z+=relief*c+.45*lift*c
    x+=relief*s
    y-=lift+quiff*.7*sin(swirl)*smooth(y,57,23)
    if not paint: return x,y,z
    # The face is projected only on the anterior mask. The nose, cheeks,
    # temples, hairline and back meet on continuous curved geometry.
    front_uv=sample(245.05+clip(x,-w+1.4,w-1.4),np.maximum(y,24))
    profile=sample(clip(z,back+2,front-2),np.maximum(y,25))
    rear=sample(1277.8-x*.978,np.maximum(24,y-1.5))
    crown=smooth(y,62,54)
    front_uv=mix(front_uv,hair(front_uv),crown)

    # Ear relief has its own surface. Pad the head directly beneath it.
    profile=fill(profile,[205,138,98],smooth(y,95,105)*smooth(y,141,130)*smooth(z,905,914)*smooth(z,936,929))
    profile=mix(profile,hair(profile),np.maximum(crown,smooth(y,84,66)*smooth(z,962,950)))
    rear=mix(rear,hair(rear),smooth(y,111,85))
    result=mix(profile,rear,smooth(-c,.32,.82))
    plane=smooth(c,.18,.59)
    result=mix(result,front_uv,plane)
    result=fill(result,[229,158,115],smooth(y,141,159)*smooth(c,.72,-.25)*.46)
    return result

for side in [-1,1]:
    def ear(u,v,paint):
        a,s,c=ring(u)
        y=99.5+38*v
        w=lookup(y,[(99.5,.4),(101,5),(106,9),(111,10.8),(119,10.2),(128,8.1),(134,5.8),(137.5,.5)])
        k=(y-118)/19
        t=w*s
        # The helix curls out from the skull, the lobe turns inward.
        cup=(2.2*bell(s,.70,.19)-3.4*bell(s,.12,.34)+.85*bell(s,-.36,.16))*bell(k,-.1,.61)*smooth(c,0,.4)
        x=side*(42.8+t*.70-k*2.1+(c*w*.48+cup)*.64)
        z=921.5-t*.87+(c*w*.63+cup)*.81+4*k
        if not paint: return x,y,z
        profile=sample(920.5-w*s*.91+3.7*k,clip(y,101,135))
        front=sample(245+side*(45.9+t*.84-k*2.4),clip(y,102,135))
        rear=sample(1278-side*(46+t*.75-k*2),clip(y,103,135))
        col=mix(skin(rear),skin(profile),smooth(c,-.85,.3))
        col=mix(col,skin(front),smooth(c,.2,.95)*.57)
        # Match the hidden root of the pinna with the adjacent temple.
        root=skin(sample(np.full_like(y,942),clip(y,103,135)))
        return mix(col,root,.75*smooth(c,.1,-.8))*(1-.18*bell(s,.12,.34)*bell(k,-.1,.61)*smooth(c,0,.4))[...,None]
    patch('Ears','Head',48,40,ear,(160,112),'Portrait',flip=side<0)

def neck(u,v,paint):
    a,s,c=ring(u)
    y=104+111*v
    w,b,f=lookup(y,[(104,24,883,947),(126,33,884,953),(146,34.8,889,960),
        (162,34.2,890,961),(179,35.6,889,961),(195,37.5,886,964),(215,41,884,960)])
    x=w*s
    z=(b+f+(f-b)*c)/2+bell(y,182,6)*bell(x,0,6)*smooth(c,.4,1)*1.5
    if not paint:return x,y,z
    # Remap the shirt boundary, retain the nape fade.
    fy=np.minimum(y,197-17*abs(s))
    fc=skin(sample(245+.91*x,np.maximum(177,fy)))
    fc=fc*(.75+.25*smooth(y,160,185))[...,None]
    sc=skin(sample(clip(z,892,955),clip(y,141,166+9*c)))
    bc=sample(1278-x*.91,clip(y,105,163))
    return mix(mix(sc,bc,smooth(-c,.14,.7)),fc,smooth(c,.18,.84))

# Seamless jaw / neck surface. Intersect the actual head and neck
# cross sections along rays, then use a compact smooth maximum around their
# intersection. Reproject colours from each original surface using the same
# intersection coordinates. No hidden overlapping neck shell or neck cap.
def unified_portrait(u,v,paint):
    y=22+193*v
    hv=clip((y-22)/152,0,1)
    orig=head_shape(u,hv,paint)
    if paint:
        out=np.asarray(orig).copy()
    else:
        out=np.stack(orig,-1)
    # Interpolate radial sections only below the cheek line.
    for i,yy in enumerate(y[:,0]):
        if yy<=132:continue
        uu=u[i]
        a,ss,cc=ring(uu)
        # Neck centre and actual cross section as calibrated from the sheet.
        nw,nb,nf=lookup(yy,[(104,24,883,947),(126,33,884,953),(146,34.8,889,960),
            (162,34.2,890,961),(179,35.6,889,961),(195,37.5,886,964),(215,41,884,960)])
        mid=(nb+nf)/2
        nd=(nf-nb)/2
        nr=1/np.sqrt((ss/nw)**2+(cc/nd)**2)
        nx,nz=nr*ss,mid+nr*cc
        na=(np.arctan2(nx/nw,(nz-mid)/nd)/(2*pi)+.5)%1
        nc=neck(na,np.full_like(na,(yy-104)/111),paint)
        if yy>=174:
            if paint:out[i]=nc
            else:out[i]=np.stack(nc,-1)
            continue
        # Intersect radial ray with every segment on the sculpted head.
        steps=384
        hs=np.linspace(0,1,steps+1)
        hx,hy,hz=head_shape(hs,np.full_like(hs,(yy-22)/152),False)
        p0=np.stack([hx[:-1],hz[:-1]-mid],-1)
        edge=np.diff(np.stack([hx,hz-mid],-1),axis=0)
        vx,vz=ss[:,None],cc[:,None]
        det=vx*edge[:,1]-vz*edge[:,0]
        safe=np.where(abs(det)<1e-10,1e-10,det)
        dist=(p0[:,0]*edge[:,1]-p0[:,1]*edge[:,0])/safe
        frac=(p0[:,0]*vz-p0[:,1]*vx)/safe
        valid=(abs(det)>1e-10)&(frac>=-1e-6)&(frac<=1+1e-6)&(dist>0)
        dist=np.where(valid,dist,-1000)
        j=dist.argmax(axis=1)
        ix=np.arange(len(uu))
        hr=dist[ix,j]
        hu=(j+clip(frac[ix,j],0,1))/steps
        # Smooth union on a small physical scale preserves chin and jaw.
        blend=clip(.5+.5*(hr-nr)/6.0,0,1)
        radius=nr*(1-blend)+hr*blend+6.0*blend*(1-blend)
        morph=smooth(yy,132,147)
        if paint:
            hc=head_shape(hu,np.full_like(hu,(yy-22)/152),True)
            # Feather only the colour junction more widely than the
            # geometry, leaving the chin's natural shading intact.
            cb=smooth(hr-nr,-7.0,12.0)
            mixed=mix(nc,hc,cb)
            out[i]=mix(out[i],mixed,morph)
        else:
            merged=np.stack([radius*ss,np.full_like(ss,yy),mid+radius*cc],-1)
            out[i]=out[i]*(1-morph)+merged*morph
    return out if paint else np.moveaxis(out,-1,0)

patch('Portrait','neck',256,256,unified_portrait,(1800,1024),'Portrait')

def shirt_profile(y):
    return lookup(y,[(177,31,888,955),(194,44,881,959),(204,63,875,965),
        (215,88,867,971),(227,105,860,979),(238,111,856,984),
        (257,105,850,989),(286,93,849,993),(306,87,851,993.5),
        (340,82.5,857,994.5),(369,77.5,865,995),(393,75,871,994.5),
        (414,80,876,996),(423,81,874,996),(428,78,878,996),(437,75.5,878,995.5),(453,70,889,986)])

def shirt(u,v,paint):
    a,s,c=ring(u)
    y=177+(268-9*s*s-6*smooth(-c,.1,.9))*v
    w,b,f=shirt_profile(y)
    x=w*s
    drape=1.9*bell(abs(x),41,26)*bell(y,280,36)-1.4*bell(x,0,13)*bell(y,284,30)
    ridge=(1.05*smooth(y,220,239)*smooth(abs(x-1),9,7))
    fold=(2.8*sin(y*.26+3*s+1.5*sin(5*a))*bell(y,420,21)+
          1.65*sin(y*.19-6*s+cos(7*a))*bell(y,386,40)*abs(s)+
          1.4*cos(y*.24-9*s)*bell(y,306,22)*abs(s))
    z=(b+f)/2+(f-b)/2*signed(c,.91)+(ridge+drape)*smooth(c,.35,.8)+fold*c
    x+=fold*s*.55
    if not paint:return x,y,z
    # Follow the dipped waist to the belt in all views.
    yf=np.minimum(y,433-11*s*s)
    fc=cloth(sample(245+clip(x,-w+2.6,w-2.6),yf))
    bc=cloth(sample(1278-clip(x,-w+3,w-3),np.minimum(y-3,424)))
    # Sleeve hides the lateral chest in the profile.
    side=cloth(sample(clip(z,953,f-3),clip(y,227,423)))
    side=fill(side,[29,59,132],.42+.4*bell(y,314,60))
    side=fill(side,[46,82,173],.82*smooth(y,276,211))
    fc=fill(fc,[49,83,169],smooth(fc[...,0],65,120)*smooth(y,247,197)*smooth(abs(x),14,50))
    return mix(mix(side,bc,smooth(-c,.16,.71)),fc,smooth(c,.04,.62))

patch('Shirt','torso',120,100,shirt,(1100,600))

def collar(u,v,paint):
    a,s,c=ring(u)
    dip=smooth(c,-.38,1)*(5+27*(1-abs(s)**.74))
    y=169+21*v+dip*(1-.20*v)+2.5*smooth(-c,.15,.95)*(1-v)
    x=(35.8+v*5.2)*s
    z=923+(37+4*v)*c+4*smooth(c,.3,1)
    if not paint:return x,y,z
    col=cloth(sample(1278-32*s,169+14*v))
    return fill(col,[39,72,151],.42+.33*smooth(c,-.3,1))*(1-.17*bell(v,.98,.12))[...,None]
patch('Collar','Chest',80,16,collar,(480,80),cap=False)

for side in [-1,1]:
    def wing(u,v,paint):
        # The two folded points sit proud of the shirt.
        x=side*((2.5+33.5*u)*(1-v)+(23+20*u)*v)
        y=(201-24*u**1.25)*(1-v)+(224-28*u)*v
        w,b,f=shirt_profile(y)
        z0=(b+f)/2+(f-b)/2*np.maximum(.005,1-(x/w)**2)**.45
        z1=924+(41+v*3)*np.sqrt(np.maximum(.001,1-(x/(37+v*9))**2))
        z=.5*(z0+z1+np.sqrt((z0-z1)**2+1.8**2))+.4+1.1*sin(pi*u)+.5*sin(pi*v)-.6*smooth(v,.9,1)-.6*smooth(v,.15,0)
        if not paint: return x,y,z
        return fill(cloth(sample(245+x,y)),[32,61,140],.18)*(1-.18*bell(v,.97,.05))[...,None]
    patch('Collar','Chest',30,20,wing,(126,96),flip=side<0,wrap=False,cap=False)

def sleeve(u,v,paint):
    a,s,c=ring(u)
    y=221+278*v
    X,W,Z,D=lookup(y,[(221,96,2,906,4),(226,98,13,904,24),(236,102,19,905,36),
        (254,106,23,906,43),(275,108.5,24,905,42),(307,110,24.8,905,37),
        (343,113,26,906,35),(363,115,25,906,33),(375,117,25.9,907,32),
        (384,118,27.4,908,34),(396,120,26.8,911,32),(401,121,25,912,32),
        (411,122,26.7,914,32),(440,123,26,920,31),(463,124,23.8,925,27),
        (473,124,24,928,26),(482,124,21.5,931,24),(499,124,17,937,20)])
    wr=(sin(.32*y+5*s+1.4*sin(3*a))*1.6*bell(y,392,17)
       +1.4*cos(.31*y+6*s)*bell(y,478,16)+.85*sin(y*.13+5*s)*bell(y,302,47))
    x=side*(X+(W+wr)*s)
    z=Z+(D+wr)*c
    y+=2.6*s*bell(y,391,21)-4.5*s*bell(y,476,21)
    if not paint:return x,y,z
    fc=cloth(sample(245+side*(X+np.maximum(0,W-2.7)*s),y))
    bc=cloth(sample(1278-side*(X+np.maximum(0,W-3)*s),y))
    sc=cloth(sample(clip(z,Z-D+3,Z+D-3),clip(y,224,489)))
    sc=fill(sc,[27,56,126],.52*smooth(-s,0,.7))
    result=mix(mix(sc,bc,smooth(-c,.23,.74)),fc,smooth(c,.15,.74))
    shoulder=smooth(y,275,225)
    tone=mix(np.array([35,67,141]),np.array([49,86,176]),smooth(c,-.6,.9))
    return mix(result,tone,shoulder*(.72+.24*smooth(result[...,0],67,115)))

def cuff(u,v,paint):
    a,s,c=ring(u)
    y=490+38*v-3*s+3*c
    r=1.8*bell(v,.07,.07)+.65*bell(v,.94,.06)
    x=side*(124.5+(18.4-v*1.1+r)*s)
    z=934+10*v+(22.6+r-.5*v)*c
    if not paint:return x,y,z
    return mix(cloth(sample(245+side*(124+s*15.3),495+20*v)),
               cloth(sample(1278-side*(124+s*15.3),495+28*v)),smooth(-c,0,.8))
for side,S in [(-1,'.R'),(1,'.L')]:
    patch('Sleeves','arm'+S,64,90,sleeve,(360,480),flip=side<0)
    patch('Cuffs','Forearm'+S,36,9,cuff,(162,56),flip=side<0)


def hipshape(y):
    return lookup(y,[(427,72,881,992),(442,75,878,993),(450,77,875,994),
                     (471,84.5,864,995),(494,90,858,995),(512,91,858,994),(531,92,862,990)])

def hip(u,v,paint):
    a,s,c=ring(u)
    y=444+87*v-(8*s*s+6*smooth(-c,.1,.9))*(1-v)
    w,b,f=hipshape(y)
    x=w*s
    z=.5*(b+f+(f-b)*signed(c,.87))
    z+=smooth(c,.17,.9)*(.65*bell(x,-1,2.4)-1.4*bell(x,0,8)*bell(y,530,16))
    z+=smooth(-c,.15,.98)*3.2*bell(x,0,7)*smooth(y,479,525)
    if not paint:return x,y,z
    fc=chino(sample(243.5+clip(x,-w+4,w-4),np.maximum(y,463-8*s*s)))
    bc=chino(sample(1278-clip(x,-w+4,w-4),np.maximum(y,453)))
    sc=chino(sample(clip(z,b+6,899),np.maximum(y,469)))
    sc=fill(sc,[207,164,129],.45+.55*smooth(y,471,504))
    fc=fill(fc,[217,180,144],smooth(abs(x),65,83)*smooth(y,465,516))
    bc=fill(bc,[209,172,140],smooth(abs(x),63,81)*smooth(y,466,510))
    return mix(mix(sc,bc,smooth(-c,.25,.68)),fc,smooth(c,.08,.56))
patch('Trousers','Hips',72,21,hip,(664,142),cap=False)

def trouser(u,v,paint):
    # Outer 3/4 of each top ring shares its boundary with the waistband.
    # The inner quarter runs down the curved inseam under the crotch.
    y=531+398*v
    t=clip(u/.75,0,1)
    q=clip((u-.75)*4,0,1)
    angle=t*pi
    w,b,f=hipshape(y)
    X,W,B,F=lookup(y,[(531,45,46,861,992),(548,45,46,870,988),
        (562,46.6,45,875,986),(593,48.8,43.5,877,980),(623,51.3,40.5,876,973),
        (666,54,36,875,963),(694,55.8,34.4,871,958),(713,56.9,32.4,868,954),
        (732,58.4,31.8,865,950),(748,59,32.6,863,945),(771,60.3,33,859,941),
        (793,60.6,32,858,935),(823,60.5,30.5,861,931),(849,60.7,29,863,933),
        (870,61,28.5,864,936),(891,61,26.8,865,940),(915,61,24,865,942),(929,61,23.5,865,944)])
    theta=(u-.124)*2*pi
    s,c=sin(theta),cos(theta)
    outer=np.where(u<=.75,w*sin(angle),0)
    D=np.where(u<=.75,signed(cos(angle),.87),-cos(pi*q))
    top=.5*(b+f+(f-b)*D)
    top+=smooth(D,.17,.9)*(.65*bell(side*outer,-1,2.4)-1.4*bell(outer,0,8))
    top+=smooth(-D,.15,.98)*3.2*bell(outer,0,7)
    blend=smooth(y,531,580)
    x=outer*(1-blend)+(X+W*s)*blend
    creases=(1.7*sin(y*.16-3*s+side)*bell(y,727,33)+
        1.15*sin(y*.18+4*s)*bell(y,853,35)+1.4*cos(y*.24-3*s)*bell(y,551,13))
    z=top*(1-blend)+.5*(B+F+(F-B)*signed(c,.90))*blend
    z+=smooth(y,531,549)*c*(creases+1.5*bell(s,.035,.075)+1.45*bell(y,924,5))
    # A shallow gathering of the fabric near the knee and the ankle.
    x=side*(x+creases*s*.52*smooth(y,531,549))
    y+=18*sin(pi*q)**1.4*clip(1-(y-531)/49,0,1)-7*smooth(y,874,929)*smooth(c,0,1)
    if not paint:return x,y,z
    yf=np.minimum(y,912)
    xf=clip(side*x,np.maximum(0,(X-W+3)*blend),X+W-3)
    xf=np.minimum(xf,74+40*smooth(y,608,653))
    xf=np.maximum(xf,2+(X-W+1)*smooth(y,538,564))
    fc=chino(sample(243.6+side*xf,yf))
    bc=chino(sample(1278-side*xf,np.minimum(y,922)))
    sc=chino(sample(clip(z,B+6,F-7),np.maximum(632,np.minimum(923,y))))
    sc=fill(sc,[207,164,129],smooth(y,657,538))
    fc=fill(fc,[217,180,144],smooth(abs(x),65,83)*smooth(y,578,533))
    bc=fill(bc,[209,172,140],smooth(abs(x),63,81)*smooth(y,578,533))
    sc*=(1-.22*smooth(s,-.27,-1)*smooth(y,533,591))[...,None]
    proj=c*blend+D*(1-blend)
    return mix(mix(sc,bc,smooth(-proj,.1,.72)),fc,smooth(proj,.08,.64))

def belt(u,v,paint):
    a,s,c=ring(u)
    y=437.5+18.7*v-8.5*s*s-6*smooth(-c,.1,.9)
    w,b,f=hipshape(y)
    w+=2.1+1.1*sin(pi*v)
    z=.5*(b+f+(f-b+7)*signed(c,.89))
    x=w*s
    if not paint:return x,y,z
    col=sample(245+clip(x,-72,72),y+2-3*v)
    return mix(fill(col,[36,29,28],smooth(col[...,0],49,102)),[40,33,30],.27+.66*smooth(-c,0,.4))
patch('Belt','Hips',72,6,belt,(582,30),'Leather',cap=False)

def shoe(u,v,paint):
    # Heel to toe around the last's long axis. Vary width and vamp height
    # independently, then flare the forefeet out by nine degrees.
    a,s,c=ring(u)
    z=868+160*v
    w,h,base=lookup(z,[(868,1,946,967),(872,17,934,972),(886,21.9,921,973),
        (903,21,916,973),(923,21.5,921,970),(942,24,926,971),(956,25,940,974),
        (980,28,951,975),(1003,28.6,953,975),(1017,26,955,975),(1025,17,959,975),(1028,2,965,973)])
    x=side*(60+(z-901)*.145+w*signed(s,.87))
    y=(h+base-(base-h)*signed(c,.75))/2
    if not paint:return x,y,z
    sc=sample(clip(z,875,1023),clip(y,930,972))
    fc=sample(245+side*(59+(z-901)*.144+(w-3)*s),clip(y,921,975))
    col=mix(sc,fc,.72*smooth(c,.08,.95))
    return fill(col,[39,34,32],smooth(col[...,0],94,155))

def palm(u,v,paint):
    a,s,c=ring(u)
    y=519+59*v
    X,W,Z,D=lookup(y,[(519,124,14,940,17),(530,124,15,943,19),
        (544,123.5,16,949,22),(558,122,16,954,26),(570,121,16,957,25),
        (575,120,14,958,23),(578,120,10,958,19)])
    x=side*(X+W*s*.91-D*c*.24)
    z=Z+D*c+4*s
    if not paint:return x,y,z
    fc=skin(sample(245+side*(X+11*s),clip(y,538,568)))
    sc=skin(sample(clip(z,Z-D+4,Z+D-4),clip(y,533,573)))
    return fill(mix(sc,fc,smooth(c,-.2,.9)),[222,146,99],.47)
for side,S in [(-1,'.R'),(1,'.L')]:
    patch('Trousers','leg'+S,48,70,trouser,(318,490),flip=side<0,cap=False)
    patch('Oxfords','Foot'+S,36,36,shoe,(190,230),'Leather',flip=side<0)
    patch('Hands','Hand'+S,26,18,palm,(140,92),'Portrait',flip=side<0)
    for i in range(5):
        def digit(u,v,paint):
            a,s,c=ring(u)
            if i==4:
                X,y,Z,r=lookup(v,[(0,119,535,957,5),(.28,109,549,966,8.7),
                    (.58,102,566,970,7.3),(.89,99,588,966,5.8),(1,99,594,964,.55)])
            else:
                dy=[-4,0,-3,-12][i]
                X,y,r=lookup(v,[(0,119,564,6),(.2,121,576,7),(.50,119,594,6.3),
                    (.68,114,605,5.8),(.93,105,616,4.7),(1,102,619,.6)])
                y+=dy*v
                X+=(i-1)*3.65
                Z=976-i*12.3-7*v+2*sin(v*pi)
                r*=1-i*.039
            x=side*(X+r*s*1.10)
            z=Z+r*c
            if not paint:return x,y,z
            col=skin(sample(clip(z,936,977),clip(y,541,610)))
            nail=bell(v,.872,.068)*smooth(s,.35,.8) if i<4 else 0
            return fill(fill(col,[224,147,101],.78)*(.94+.092*c+.04*s)[...,None],[242,176,139],.62*nail)
        patch('Hands','Hand'+S,14,15,digit,(53,78),'Portrait',flip=side<0)


# Accessory geometry. Independent materials for metal, horn, suede and glass.
def solid(group,bone,material,origin,scale,axes=np.eye(3),power=.36,n=16,m=9):
    def shape(u,v,paint):
        a,s,c=ring(u)
        b=(v-.5)*3.12
        h=cos(b)
        xyz=np.stack([signed(s*h,power),signed(sin(b),power),signed(c*h,power)],-1)
        return np.moveaxis((xyz*scale)@axes+origin,-1,0)
    patch(group,bone,n,m,shape,None,material)

def piping(group,bone,mat,points,r,n=7):
    points=np.array(points,dtype=float)
    tangent=np.gradient(points,axis=0)
    tangent/=np.linalg.norm(tangent,axis=1)[:,None]
    guide=np.eye(3)[np.argmin(np.max(abs(tangent),axis=0))]
    A=np.cross(tangent,guide)
    A/=np.linalg.norm(A,axis=1)[:,None]
    B=np.cross(A,tangent)
    def tube(u,v,paint):
        a,s,c=ring(u)
        xyz=points[:,None,:]+r*(s[...,None]*A[:,None,:]+c[...,None]*B[:,None,:])
        return np.moveaxis(xyz,-1,0)
    patch(group,bone,n,len(points)-1,tube,None,mat,flip=False)

for y in [210,240,278,320,363,408]:
    w,b,f=shirt_profile(float(y))
    z=f+(2.4 if y==210 else .9)
    if y==408:z+=2.1
    solid('Pearl buttons','torso','Pearl',(1,y,z),(4.1,4.1,1.3),power=.94)
    for k in (-1,1):
        solid('Pearl buttons','torso','Thread',(1+k*1.1,y,z+1.24),(.48,.49,.22),power=1,n=7,m=4)
for k in [-1,1]:
    solid('Buckle','Hips','Nickel',(4+12*k,447,1000),(1.2,10.1,1.5))
    solid('Buckle','Hips','Nickel',(4,447+9.3*k,1000),(12,1,1.5))
solid('Buckle','Hips','Black leather',(4,447,998),(13,9.3,1.45))
solid('Buckle','Hips','Nickel',(-4.3,447,1002),(5,1.05,1))
for angle in [-2.77,-1.7,-.53,.53,1.7,2.77]:
    def loop(u,v,paint):
        a=angle+(u-.5)*.084
        s,c=sin(a),cos(a)
        y=434+26*v-8*s*s-6*smooth(-c,.1,.9)
        w,b,f=hipshape(y)
        r=-1.5+6.6*sin(pi*v)**.25
        return (w+r)*s,y,.5*(b+f+(f-b+2*r)*signed(c,.89))
    patch('Loops','Hips',5,9,loop,None,'Twill',wrap=False,cap=False)

for side,S in [(-1,'.R'),(1,'.L')]:
    bone='Foot'+S
    def sole(u,v,paint):
        a,s,c=ring(u)
        z=948+81*signed(c,.72)
        width=(27+3*smooth(z,919,962))*signed(s,.65)
        width*=1+.04*sin(pi*v)
        x=side*(60+(z-901)*.145+width)
        y=971+v*11-10*bell(z,926,26)+2*smooth(z,949,990)-5*bell(z,1031,17)
        return x,y,z
    patch('Outsoles',bone,64,5,sole,None,'Sole',flip=side<0)
    solid('Outsoles',bone,'Sole',(59*side,975,891),(24,9,22),power=.32,n=22)
    solid('Outsoles',bone,'Black leather',(61*side,915,906),(18,19,19),power=.66)
    for j in range(5):
        path=[]
        for t in np.linspace(-1,1,10):
            z=936+6.6*j+2.4*t
            x=60+(z-901)*.145
            y=lookup(z,[(930,923),(942,926),(956,940),(980,951)])
            path.append((side*(x+t*(12+j)),y+5.9*t*t-1.6,z))
        piping('Laces',bone,'Lace',path,1.08)
    solid('Pearl buttons','Forearm'+S,'Pearl',(side*143,514,940),(1.1,3.8,3.8),power=1,n=14)
    solid('Pearl buttons','Forearm'+S,'Pearl',(side*124,515,920),(3.1,3.1,1.2),power=1,n=14)
solid('Watch','Forearm.L','Black leather',(124,522,942),(19.8,6.1,24.3),power=.68,n=30)
ang=.50
normal=np.array([sin(ang),0,cos(ang)])
axes=np.array([[cos(ang),0,-sin(ang)],[0,1,0],normal])
centre=np.array([135,522,962])
def dial(name,mat,o,r,h):
    def cylinder(u,v,paint):
        a,s,c=ring(u)
        x,y,z=np.moveaxis(np.stack([s*r,-c*r,v*h],-1)@axes+o,-1,0)
        return x,y,z
    patch('Watch','Forearm.L',32,1,cylinder,None,mat,flip=False)
dial('Case','Nickel',centre,11.3,3.7)
dial('Face','Dial',centre+normal*3.65,9.75,.41)
for hour in range(12):
    a=hour*pi/6
    pos=centre+normal*4.2+8.1*(axes[0]*sin(a)+axes[1]*cos(a))
    solid('Watch','Forearm.L','Pearl',pos,(.41,.45,.21),axes,power=1,n=6,m=4)
for length,a in [(6.9,1.02),(5.4,-1.16)]:
    O=centre+normal*4.3
    piping('Watch','Forearm.L','Nickel',[O,O+length*(axes[0]*sin(a)-axes[1]*cos(a))],.48)


# Pack texture islands into one embedded atlas.
def atlas_texture():
    pad=8
    width=4096
    shelves=[]
    for p in sorted((p for p in patches if p['tex'] is not None),key=lambda p:-p['tex'].shape[0]):
        h,w=p['tex'].shape[:2]
        for shelf in shelves:
            if shelf[1]+w+2*pad<=width:break
        else:
            shelf=[sum(q[2] for q in shelves),0,h+2*pad]
            shelves.append(shelf)
        p['rect']=shelf[1]+pad,shelf[0]+pad,w,h
        shelf[1]+=w+2*pad
    height=(sum(q[2] for q in shelves)+7)//8*8
    rgba=np.ones((height,width,4),dtype='f')
    rgba[:,:,:3]=.17
    for p in patches:
        if 'rect' not in p:continue
        x,y,w,h=p['rect']
        padded=np.pad(p['tex'],((pad,pad),(pad,pad),(0,0)),mode='edge')
        rgba[y-pad:y+h+pad,x-pad:x+w+pad,:3]=np.clip(padded,0,255)/255.
        p['rect']=x/width,1-y/height,w/width,-h/height
    img=bpy.data.images.new('Anton • UV',width,height,alpha=False)
    img.pixels.foreach_set(np.ascontiguousarray(rgba[::-1]).ravel())
    img.file_format='PNG'
    img.filepath_raw=str(OUT/'atlas.png')
    img.save()
    img.pack()
    return img
atlas=atlas_texture()
bpy.data.images.remove(source)
materials={}
def material(name,rgh,metal=0,color=None):
    ma=bpy.data.materials.new(name)
    ma.use_nodes=True
    ma.use_backface_culling=False
    n=ma.node_tree.nodes
    ps=n.get('Principled BSDF')
    ps.inputs['Roughness'].default_value=rgh
    ps.inputs['Metallic'].default_value=metal
    if color:
        ps.inputs['Base Color'].default_value=(*[c/255 for c in color],1)
    else:
        img=n.new('ShaderNodeTexImage')
        img.location=(-440,260)
        img.image=atlas
        ma.node_tree.links.new(img.outputs['Color'],ps.inputs['Base Color'])
    materials[name]=ma
material('Portrait',.76)
material('Chestnut',.61)
material('Tailoring',.87)
material('Leather',.48)
for name,col,r,m in [('Twill',(156,95,57),.88,0),('Pearl',(222,216,203),.33,.16),
        ('Nickel',(174,158,138),.30,.72),('Dial',(4,5,8),.44,.15),
        ('Thread',(35,49,82),.89,0),('Black leather',(5,4,4),.49,0),
        ('Sole',(3,2,2),.62,0),('Lace',(4,3,3),.65,0)]:
    material(name,r,m,col)

# Skeleton in a relaxed standing rest pose.
rigdata=bpy.data.armatures.new('Anton Skeleton')
rig=bpy.data.objects.new('Anton Smyslov',rigdata)
scene.collection.objects.link(rig)
bpy.context.view_layer.objects.active=rig
rig.select_set(True)
bpy.ops.object.mode_set(mode='EDIT')
def bone(name,head,tail,parent=None):
    b=rigdata.edit_bones.new(name)
    b.head=world(*head)
    b.tail=world(*tail)
    if parent:b.parent=rigdata.edit_bones[parent]
bone('Hips',(0,528,927),(0,430,928))
bone('Spine',(0,430,928),(0,316,921),'Hips')
bone('Chest',(0,316,921),(0,209,922),'Spine')
bone('Neck',(0,209,922),(0,146,922),'Chest')
bone('Head',(0,146,922),(0,43,924),'Neck')
for side,S in [(-1,'.R'),(1,'.L')]:
    bone('Clavicle'+S,(0,227,920),(101*side,244,911),'Chest')
    bone('UpperArm'+S,(101*side,244,911),(118*side,384,908),'Clavicle'+S)
    bone('Forearm'+S,(118*side,384,908),(124*side,526,941),'UpperArm'+S)
    bone('Hand'+S,(124*side,526,941),(116*side,602,948),'Forearm'+S)
    bone('Thigh'+S,(46*side,504,930),(57*side,719,918),'Hips')
    bone('Shin'+S,(57*side,719,918),(61*side,919,904),'Thigh'+S)
    bone('Foot'+S,(61*side,919,904),(73*side,960,1004),'Shin'+S)
bpy.ops.object.mode_set(mode='OBJECT')
def weights(kind,y):
    if kind=='neck':
        return [('Chest',smooth(y,171,202)),('Neck',1-smooth(y,171,202)-smooth(y,181,137)),('Head',smooth(y,181,137))]
    if kind=='torso':
        h=smooth(y,390,442)
        c=smooth(y,359,280)
        return [('Chest',c),('Spine',1-c-h),('Hips',h)]
    if kind.startswith('arm'):
        S=kind[-2:]
        a=smooth(y,277,224)*.83
        b=smooth(y,353,418)
        return [('Clavicle'+S,a),('UpperArm'+S,1-a-b),('Forearm'+S,b)]
    if kind.startswith('leg'):
        S=kind[-2:]
        a=smooth(y,589,530)
        b=smooth(y,680,763)
        return [('Hips',a),('Thigh'+S,1-a-b),('Shin'+S,b)]
    return [(kind,np.ones_like(y))]

def make_object(group,parts):
    verts,faces,uvs,bindings,polymats=[],[],[],[],[]
    mats=[]
    for p in parts:
        geo=p['xyz']
        m,n=geo.shape[0]-1,geo.shape[1]-1
        start=len(verts)
        if p['mat'] not in mats:mats.append(p['mat'])
        mat=mats.index(p['mat'])
        count=n if p['wrap'] else n+1
        block=geo[:,:count,:].reshape(-1,3)
        verts.extend(world(*q) for q in block)
        idx=np.arange((m+1)*count).reshape(m+1,count)+start
        if p['wrap']: idx=np.hstack([idx,idx[:,:1]])
        uv=np.stack(grid(n,m),-1)
        if 'rect' in p:
            x,y,w,h=p['rect']
            uv=uv*[w,h]+[x,y]
        face_ids=np.stack([idx[:-1,:-1],idx[1:,:-1],idx[1:,1:],idx[:-1,1:]],-1).reshape(-1,4)
        quv=np.stack([uv[:-1,:-1],uv[1:,:-1],uv[1:,1:],uv[:-1,1:]],-2).reshape(-1,4,2)
        step=-1 if p['flip'] else 1
        faces.extend(face_ids[:,::step].tolist())
        uvs.extend(quv[:,::step].reshape(-1,2).tolist())
        polymats.extend([mat]*len(face_ids))
        if p['wrap'] and p['cap']:
            for row,orient in [(0,step),(m,-step)]:
                faces.append(idx[row,:n][::orient].tolist())
                uvs.extend(uv[row,:n][::orient].tolist())
                polymats.append(mat)
        for b,wt in weights(p['bone'],block[:,1]):
            wt=np.rint(wt*1000).astype('i')
            for val in np.unique(wt):
                if val>0: bindings.append((b,(start+np.where(wt==val)[0]).tolist(),val/1000))
    mesh=bpy.data.meshes.new(group)
    mesh.from_pydata(verts,[],faces)
    mesh.update()
    obj=bpy.data.objects.new(group,mesh)
    scene.collection.objects.link(obj)
    for ma in mats: mesh.materials.append(materials[ma])
    mesh.polygons.foreach_set('material_index',np.array(polymats,dtype='i'))
    mesh.polygons.foreach_set('use_smooth',np.array([len(f)==4 for f in faces],dtype=bool))
    if any('rect' in p for p in parts):
        mesh.uv_layers.new(name='Atlas').data.foreach_set('uv',np.asarray(uvs,dtype='f').ravel())
    for name,ids,w in bindings:
        vg=obj.vertex_groups.get(name) or obj.vertex_groups.new(name=name)
        vg.add(ids,w,'REPLACE')
    obj.parent=rig
    obj.modifiers.new('Skeleton','ARMATURE').object=rig
    return obj

objects={k:make_object(k,[p for p in patches if p['group']==k]) for k in dict.fromkeys(p['group'] for p in patches)}
# One seamless, quiet 5-second breathing and glance cycle.
scene.render.fps=24
scene.frame_start=1
scene.frame_end=121
for b,angles in [('Chest',(.014,0,0)),('Neck',(-.008,0,0)),('Head',(.009,.077,-.026))]:
    pb=rig.pose.bones[b]
    pb.rotation_mode='XYZ'
    for i in range(9):
        val=math.sin(i*math.pi/4)
        pb.rotation_euler=tuple(q*val for q in angles)
        pb.keyframe_insert(data_path='rotation_euler',frame=1+i*15)
rig.animation_data.action.name='Calm'
scene.frame_set(1)
scene.view_settings.view_transform='Standard'
bpy.ops.export_scene.gltf(filepath=str(OUT/'anton.glb'),export_format='GLB',export_image_format='JPEG',
    export_jpeg_quality=96,export_skins=True,export_animations=True,export_frame_step=3,export_yup=True)
# Move skinned nodes out of Blender's identity armature container. This
# keeps clients that ignore transforms on skinned children interoperable.
import json
import struct
path=OUT/'anton.glb'
data=path.read_bytes()
size=struct.unpack_from('<I',data,12)[0]
doc=json.loads(data[20:20+size])
root=doc['scenes'][doc.get('scene',0)]['nodes']
for index in root[:]:
    node=doc['nodes'][index]
    if any(t in node for t in ('matrix','scale','rotation','translation')):continue
    for child in list(node.get('children',[])):
        if 'skin' in doc['nodes'][child]:
            root.append(child)
            node['children'].remove(child)
payload=json.dumps(doc,separators=(',',':')).encode()
payload+=b' '*(-len(payload)%4)
tail=data[20+size:]
path.write_bytes(struct.pack('<4sIII4s',b'glTF',2,20+len(payload)+len(tail),len(payload),b'JSON')+payload+tail)
# Keep a self-contained editable file with an optional neutral studio setup.
scene.world=bpy.data.worlds.new('Studio')
scene.world.use_nodes=True
scene.world.node_tree.nodes['Background'].inputs[0].default_value=(.82,.81,.8,1)
scene.world.node_tree.nodes['Background'].inputs[1].default_value=.85
scene.render.engine='CYCLES'
scene.cycles.samples=16
scene.cycles.use_denoising=False
scene.render.resolution_x=720
scene.render.resolution_y=1080
scene.render.resolution_percentage=100
def aim(obj,pos,focus):
    obj.location=pos
    obj.rotation_euler=(Vector(focus)-obj.location).to_track_quat('-Z','Y').to_euler()
studio=bpy.data.collections.new('Studio • render only')
scene.collection.children.link(studio)
camera=bpy.data.objects.new('Portrait camera',bpy.data.cameras.new('Portrait lens'))
studio.objects.link(camera)
camera.data.type='ORTHO'
camera.data.ortho_scale=1.98
aim(camera,(0,-4,.89),(0,0,.89))
scene.camera=camera
for i,pos in enumerate([(-2,-3,3.8),(2,1,3)]):
    light=bpy.data.lights.new('Softbox','AREA')
    light.energy=[90,70][i]
    light.shape='DISK'
    light.size=3
    obj=bpy.data.objects.new(light.name,light)
    studio.objects.link(obj)
    aim(obj,pos,(0,0,1.15))
bpy.ops.object.select_all(action='DESELECT')
for screen in bpy.data.screens:
    for area in screen.areas:
        if area.type=='VIEW_3D':
            view=area.spaces.active
            view.overlay.show_overlays=False
            view.shading.color_type='TEXTURE'
            view.shading.light='FLAT'
            view.region_3d.view_perspective='CAMERA'
            view.region_3d.view_camera_zoom=10
bpy.ops.wm.save_as_mainfile(filepath=str(OUT/'Anton-Smyslov.blend'),compress=True)
