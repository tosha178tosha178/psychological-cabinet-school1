// Surface-space corrections authored in glTF coordinates (1 unit = 1000 below).
// This is a fixed-asset bake. The launcher's source checksum is mandatory.
#include "surface.h"
constexpr float tau=6.28318530718f;
vector<RGB> base,orm,bump;
struct Surface {
 Vec pos,normal,tangent,bitangent;
 Vec worldToLocal(Vec w)const{return {w.dot(tangent),w.dot(bitangent),w.dot(normal)};}
};
struct Pbr {Vec albedo;float rough,metal; Vec tn;};
float rnd(int i,int j,int seed=0){
 uint32_t v=uint32_t(i)*1597334677u+uint32_t(j)*3812015801u+seed*2798796415u;
 v=(v^(v>>16))*0x7feb352du;v=(v^(v>>15))*0x846ca68bu;
 return float(v^(v>>16))*4.65661287e-10f-1;
}
float noise(float x,float y,int seed=0){
 int i=floorf(x),j=floorf(y);float u=smooth(0,1,x-i),v=smooth(0,1,y-j);
 return mix(mix(rnd(i,j,seed),rnd(i+1,j,seed),u),mix(rnd(i,j+1,seed),rnd(i+1,j+1,seed),u),v);
}
float bell(float x){return expf(-x*x);}
float band(float x,float l,float r,float w){return smooth(l-w,l+w,x)*smooth(r+w,r-w,x);}
template<int N> float curve(const float (&a)[N][2],float x){
 int j=1;while(j<N-1&&x>a[j][0])++j;
 int i=j-1,h=max(i-1,0),k=min(j+1,N-1);
 float w=a[j][0]-a[i][0],u=sat((x-a[i][0])/w);
 float m0=(a[j][1]-a[h][1])/(a[j][0]-a[h][0])*w,m1=(a[k][1]-a[i][1])/(a[k][0]-a[i][0])*w;
 return mix(a[i][1],a[j][1],u*u*(3-2*u))+u*(1-u)*((1-u)*m0-u*m1);
}
// Traced independently on the two original eye openings, including their asymmetry.
// Interpolation is in model space so the corrections also work across UV islands.
void eyes(Pbr &m,Surface s){
 const float Ltop[][2]={{22.7,757.7},{26,760.1},{33,764.3},{37,766.1},{42.5,766.7},{46.5,766.3},{50.6,764.4},{53,762.1},{57.25,759.7}};
 const float Lbot[][2]={{22.7,757.7},{27.8,757.1},{32,756.6},{38,754.9},{42.4,754.25},{47,754.85},{51.2,756.5},{57.25,759.7}};
 const float Rtop[][2]={{22,758.1},{27.5,761.8},{33,765},{37.4,766.45},{42.5,766.9},{47.5,766.5},{51,764.7},{54.5,762.4},{58.4,760.15}};
 const float Rbot[][2]={{22,758.1},{29,757.5},{34,756.65},{39.5,755.05},{43,754.67},{48,755.35},{54.1,757.65},{58.4,760.15}};
 bool rt=s.pos.x>0;
 float x=fabsf(s.pos.x),y=s.pos.y;
 float top=rt?curve(Rtop,x):curve(Ltop,x),bot=rt?curve(Rbot,x):curve(Lbot,x);
 float dx=s.pos.x-(rt?42.45f:-42.65f),dy=y-(rt?761.45f:761.25f);
 float span=band(x,rt?22.45:23.1,rt?58.1:56.95,.58);
 float border=min(top-y,y-bot);
 float inside=smooth(-.52,.25,border)*span;
 float r=hypotf(dx/(rt?8.23:8.60),dy/(rt?6.95:7.25)),a=atan2f(dy,dx);
 // Rose-grey sclera and canthi. No baked catchlights.
 float corner=smooth(9,18,fabsf(dx)),tear=smooth(31,23,x);
 Vec whites=mix(Vec{229,216,204},Vec{209,174,151},corner*.58f+tear*.38f);
 whites=mix(whites,Vec{182,110,81},.78f*tear);
 float f=a*9.0f+.15f*sinf(a*13.f)+.15f*r;
 float fibres=sin(a*39+1.6f*sinf(9*a+r*3))*.22f+noise(f*3,r*4)*.52f+noise(f*1.35,r*2.6f)*.38f;
 float pupil=smooth(.435,.505,r+.005f*sinf(a*12)),limbal=smooth(.78,1,r);
 float corona=bell((r-.595f-.04f*noise(f,4))/ .118f);
 Vec brown=Vec{88,46,26}+Vec{28,22,12}*fibres+Vec{15,9,3}*corona;
 brown=brown*(1-.205f*dy/7);
 Vec ring=mix(mix(Vec{19,12,11},brown,pupil),Vec{45,23,15},limbal);
 Vec optical=mix(ring,whites,smooth(.96,1.055,r));
 optical=optical*(1-.29f*bell((top-y)/2.3f)-.095f*bell((y-bot)/.65f));
 // Preserve the eyelid line above the original aperture.
 // Soften the checkerboard above the line while retaining the original lash tips.
 float lid=band(x,19,65,4)*band(y-top,1.35,6.0,1.8);
 Vec warm=mix(Vec{126,67,39},Vec{220,142,107},smooth(.4,6.8,y-top));
 m.albedo=mix(m.albedo,warm,lid*(rt?.39f:.54f));
 float rim=bell((y-top-.22f)/.54f)*span;
 m.albedo=mix(m.albedo,Vec{67,35,23},rim*.47f);
 m.albedo=mix(m.albedo,optical,inside);
 float film=inside*smooth(22,29,x);
 m.rough=mix(m.rough,.14f+.065f*smooth(.87,1.35,r),film);
 Vec opticalN=Vec{dx*.061f,dy*.069f,.965f-.001f*(dx*dx+dy*dy)}.unit();
 Vec nt=s.worldToLocal(opticalN);
 m.tn=mix(m.tn,nt,film*.965f).unit();
}
Vec baseAt(int i){return base[clamp(i,0,int(base.size()-1))];}
// Local de-screening for the periodic crosshatch in the generated diffuse map.
// Do not average across pigment boundaries. Samples are from the unmodified atlas.
Vec clean(int i,Vec c,float tol=40){
 Vec sum=c;float sw=1;
 for(int y=-6;y<=6;y+=3)for(int x=-6;x<=6;x+=3){
  if(!(x||y))continue;
  Vec d=baseAt(i+x+y*8192),v=d-c;
  float q=(v.y*v.y+.5f*v.x*v.x+.25f*v.z*v.z)/(tol*tol);
  float w=1/(1+q*q)*((x*x+y*y>32)?.47f:1.f);
  sw+=w;sum=sum+d*w;
 }
 return sum/sw;
}
void head(Pbr &m,Surface s,int i){
 Vec p=s.pos,c=m.albedo;float y=p.y,x=fabsf(p.x),z=p.z;
 int a=i%8192,b=i/8192;
 float grain=rnd(a,b),low=noise(a*.28f,b*.28f);
 float ear=band(y,697,784,4)*smooth(103,113,x)*band(z,-98,-20,8);
 float scalp=max(smooth(807,829,y),max(smooth(0,-35,z),smooth(80,100,x))*smooth(677,756,y));
 float hair=scalp*smooth(199,99,c.x)*(1-ear);
 Vec soft=clean(i,c,53);
 float nose=smooth(101,107,z)*band(y,700,721,4);
 float lip=band(y,669,693,6)*smooth(53,38,x)*smooth(58,78,z);
 float mouthInk=lip*smooth(146,85,c.y);
 float brow=band(y,774,792,2)*band(x,18,80,5)*smooth(32,52,z)*smooth(167,89,c.x);
 float lash=band(y,758,772,2)*band(x,20,68,4)*smooth(38,59,z)*smooth(137,63,c.x);
 float skinWeight=1-max({mouthInk*.85f,brow*.71f,lash*.48f,hair*.4f});
 Vec skin=mix(c,soft,.55f+.44f*skinWeight);
 if(z>43 && x<77 && y>737 && y<779){
  // Reduce the printed shadows without shifting the socket, lashes or eyebrow.
  float socket=bell((x-42)/22)*bell((y-762)/12);
  skin=mix(skin,Vec{236,157,120},socket*.21f*smooth(64,135,soft.y));
 }
 if(z>35&&x<81&&y>769&&y<802){
  float t=x-46;
  float stroke=noise((y-.24f*t+.005f*t*t)*2.1f,t*.16f);
  skin=skin+Vec{19,14,10}*(brow*stroke);
  skin=mix(skin,Vec{238,166,127},.55f*band(y,779,796,4)*smooth(183,206,c.y));
 }
 if(z>74&&x<27&&y<724&&y>695){
  float hot=band(y,703,715,3)*band(x,9,23,2);
  skin=mix(skin,Vec{222,140,106},.43f*hot);
 }
 if(lip>0){
  skin=mix(skin,Vec{207,115,91},lip*.115f);
  skin=skin+Vec{4,2,1}*(lip*noise(p.x*1.65f,y*.29f));
 }
 if(ear>0)skin=mix(skin,Vec{237,151,110},ear*.88f*smooth(193,112,c.x));
 skin=skin+Vec{1,.85,.77}*((1.5f*grain+1.25f*low)*skinWeight);
 float tzone=bell(x/24)*bell((y-747)/65)*smooth(50,82,z);
 m.rough=.52f-.079f*tzone-.074f*lip+.028f*low+.022f*grain+.052f*brow;
 m.metal=0;
 m.tn=mix(Vec{0,0,1},m.tn,.18f+.36f*mouthInk+.3f*brow+.2f*lash);
 m.tn=(m.tn+Vec{grain,rnd(a,b,13),0}*(.021f*skinWeight)).unit();
 m.albedo=skin;
 if(hair>.001f){
  // Flow aligned with the gradients of the original strands. Short fade on the nape.
  float xx=0,xy=0,yy=0;
  for(int v=-6;v<=6;v+=4)for(int u=-6;u<=6;u+=4){
   int l=i+v*8192+u;
   float gx=baseAt(l+2).x-baseAt(l-2).x,gy=baseAt(l+16384).x-baseAt(l-16384).x;
   xx+=gx*gx;yy+=gy*gy;xy+=gx*gy;
  }
  float ang=.5f*atan2f(2*xy,xx-yy);
  float A=cosf(ang),B=sinf(ang);
  float fiber=0,slope=0;
  for(int k=-6;k<=6;k++){
   float u=(a-B*k*1.55f)*.65f,v=(b+A*k*1.55f)*.65f;
   fiber+=noise(u,v,23);
   slope+=noise(u+.6f*A,v+.6f*B,23)-noise(u-.6f*A,v-.6f*B,23);
  }
  float loft=smooth(789,863,y),detail=mix(.42f,1.f,loft);
  Vec strand=mix(soft,c,.43f)+Vec{1,.83,.62}*(detail*(fiber*2.7f+.8f*grain));
  if(y>866&&x<14&&z>48&&c.x>97)strand=mix(strand,Vec{56,29,16},smooth(97,130,c.x));
  m.albedo=mix(skin,strand,hair);
  // Curving comb lines continue over UV cuts in object space.
  float sweep=atan2f(z+37.f,y-793.f);
  float tr=p.x+29.f;
  float lock=tr+(.0032f*tr*tr-20)*sweep-33*sweep*sweep+3.1f*sinf(sweep*3+.07f*tr)+noise(tr*.06f,sweep*4,4)*1.5f;
  float strandN=noise(lock*1.14f,sweep*2,8)*.72f+noise(lock*.49f,sweep*3,2)*.53f;
  float flow=smooth(101,58,x)*smooth(805,867,y)*smooth(-141,-63,z);
  float fine=noise((p.z+.28f*p.x+.016f*(y-803)*(y-803))*.93f,y*.085f,9);
  float fade=smooth(760,824,y)*smooth(903,843,y)*smooth(68,104,x);
  float diffuse=flow*strandN*12.7f+fade*fine*5.7f;
  Vec streak=Vec{1,.79f,.56f}*diffuse;
  m.albedo=m.albedo+streak*hair;
  m.rough=mix(m.rough,.609f-.024f*loft+fiber*.008f-.04f*strandN*flow,hair);
  Vec tangent=s.worldToLocal(Vec{1,.35f*sinf(sweep),-.3f});
  m.tn=(m.tn+tangent*(strandN*flow*.112f*hair)).unit();
  m.tn=(m.tn+Vec{-A,B,0}*(slope*.026f*detail*hair)).unit();
 }
 // The original ridge above the brow was catching the back strip.
 if(z>21&&x>30&&x<85&&y>768&&y<800){
   float t=band(x,41,77,6)*band(y,775,792,3);
   m.rough=mix(m.rough,.725f,t);
   Vec dest=Vec{p.x*.0063f,.095f,.92f}.unit();
   m.tn=mix(m.tn,s.worldToLocal(dest),.68f*t).unit();
 }
 if(x>15&&x<66&&z>45&&y>748&&y<772)eyes(m,s);
}
#include "wardrobe.h"
void shade(Pbr &m,Surface s,int i){
 Vec p=s.pos,c=m.albedo;
 if(p.y>549&&fabsf(p.x)<112&&p.y<646){
  // The neck-to-collar boundary is traced by the original warm skin and blue fabric.
  if(c.x>138&&c.x-c.z>31){head(m,s,i);return;}
  if(c.x>120&&c.z>130&&c.x-c.z<38&&p.y>571){
   m.albedo=Vec{220,142,107};m.rough=.58f;m.metal=0;m.tn=Vec{0,0,1};return;
  }
 }
 if(p.y>=643)head(m,s,i);
 else wardrobe(m,s,i);
}
#include "bake.h"
