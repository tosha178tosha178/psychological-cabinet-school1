// Region-specific material work. Coordinate units here are millimetres in the GLB axes.
static const float buttons[][2]={{.6f,559.3f},{1.6f,493.9f},{1.6f,417.1f},{1.6f,332.7f},{2.1f,249.1f},{2.2f,160.9f}};
const Vec indigo{16,60,143},khaki{225,188,153},leather{16,14,15};
void seam(Pbr &m,Surface s,float offset,float along,Vec across,float weight){
 if(fabsf(offset)>2.6f)return;
 float ridge=bell(offset/.44f);
 float stitch=smooth(-.79f,-.2f,cosf(tau*along/2.95f));
 float v=weight*ridge;
 m.albedo=m.albedo*(1-.073f*bell(offset/1.2f)*weight)+Vec{23,24,27}*(stitch*v);
 m.tn=m.tn+s.worldToLocal(across)*(weight*(offset*ridge*.57f*stitch-offset*bell(offset/1.2f)*.082f));
}
void wardrobe(Pbr &m,Surface s,int i){
 Vec p=s.pos,c=m.albedo;
 float x=fabsf(p.x),y=p.y,z=p.z;
 int a=i%8192,b=i/8192;
 float grain=rnd(a,b),fiber=noise(a*.57f,b*.57f);
 bool watch=p.x>707&&p.x<754&&fabsf(z+67)<51;
 bool hand=x>670&&c.x>146&&c.x>c.z+39;
 bool cuff=x>605&&x<739;
 m.metal=0;
 if(watch&&((c.x<81&&c.z<72)||c.z>170&&c.x>108|| (y>490&&x>710&&x<750&&z<-45&&z>-90))){
  float dial=band(z,-89,-46,3)*band(x,710,749,3)*smooth(487,496,y);
  Vec strap=mix(Vec{32,20,17},c,.25f*smooth(95,50,c.x));
  m.albedo=mix(strap,Vec{60,58,56},dial)+Vec{2,2,2}*grain;
  m.metal=.65f*dial;m.rough=.42f-.14f*dial;
  m.tn=mix(Vec{0,0,1},m.tn,.48f);return;
 }
 if(hand||x>759){
  m.albedo=mix(c,clean(i,c,53),.82f);
  if(c.z>181&&c.x>190)m.albedo=mix(m.albedo,Vec{236,157,117},smooth(177,211,c.z));
  m.tn=m.tn*.33f+Vec{.016f*grain,.018f*fiber,.67f};
  m.rough=.525f+.025f*fiber;return;
 }
 if(y< -773&&(y< -850||c.x<115)){
  float sole=smooth(-911,-928,y);
  m.albedo=mix(c,leather,.4f+smooth(27,90,c.x)*.59f);
  m.rough=.355f+.17f*sole+.028f*fiber+.055f*sat((m.rough-.2f)*2);
  m.tn=m.tn*.72f+Vec{.026f*grain,.023f*fiber,.28f};
  seam(m,s,y+920,z,{0,1,0},.52f);return;
 }
 float phi=atan2f(x/177,(z+38)/132)*57.29578f;
 const float line[][2]={{0,60.9},{15,62.2},{25,64.7},{35,67.1},{45,70.5},{55,75.2},{65,79.7},{75,82.8},{85,85.6},{95,87.1},{110,89},{135,90.5},{149,90.8},{180,89.3}};
 float bot=curve(line,phi),top=bot+32.1f;
 bool blue=c.z>c.x+23&&c.z>c.y+19;
 bool loop=band(x,85,96,2)&&z>50;
 loop=loop||(x>155&&fabsf(z+64)<13)||(z< -130&&x<9);
 if(y>bot-6&&y<top+7&&!blue){
  float loopPigment=loop?smooth(47,183,c.x)*smooth(216,166,c.z):0;
  float edge=smooth(bot-1.6,bot-.6,y)*smooth(top+4.4,top+2.7,y);
  float mask=max(smooth(162,51,c.x),edge*(1-loopPigment));
  if(z>69&&p.x>-24&&p.x<39&&y>56.5)mask=max(mask,band(y,57,94,1));
  float punch=smooth(7,2,fabsf(y-bot-16))*smooth(62,34,x);
  Vec dark=mix(leather,c,.38f*smooth(80,25,c.x));
  m.albedo=mix(khaki,dark,mask)+Vec{1,1,1}*grain*1.6f;
  m.rough=mix(.72f,.41f,mask)+.03f*fiber;
  m.tn=m.tn*.35f+Vec{.021f*fiber,.018f*grain,.65f};
  for(float off:{bot+1.6f,top-1.f})seam(m,s,y-off,phi*2.7f,{0,1,0},mask*.65f*(1-punch));
  if(z>48){
   for(float h:{85.5f,94.f})seam(m,s,x-h,y,{copysignf(1,p.x),0,0},loopPigment);
  }
  return;
 }
 bool cotton=blue||y>top;
 if(cotton){
  // Clear the rim of baked white pixels at the collar and around the cuffs.
  if((x<112&&y>544)||(x>670&&x<745)){
   if(c.z>173&&c.x>96)c=indigo;
   if(c.x>c.z-20||c.z<94)c=indigo;
  }
  float replace=0;
  if(z>0&&x<18)for(auto &u:buttons){
    float d=hypotf(p.x-u[0],y-u[1]);replace=max(replace,smooth(13,10,d));
  }
  Vec refined=c;
  if(c.x>58||c.z<87||c.z>181)refined=mix(c,indigo,cuff&&c.z>195?.05f:.86f);
  if(c.z>184&&c.x>125&&x>300&&x<700)refined=c;
  // Blend out the baked dots and introduce subtle warp/weft with a matching normal.
  float weave=sinf(a*2.08f+.16f*sinf(.19f*b))*sinf(1.95f*b);
  float fluct=1.6f*grain+1.25f*fiber+2.6f*weave;
  Vec cleaned=mix(refined,indigo,.25f);
  m.albedo=mix(cleaned,indigo,replace)+Vec{.65f,.85f,1}*fluct;
  m.rough=.698f+.026f*grain+.022f*fiber;
  m.tn=m.tn*(.6f-.49f*replace)+Vec{.045f*weave+.035f*grain,.04f*fiber+.03f*rnd(a,b,95),.40f+.49f*replace};
  if(x<85&&z>12&&y>105&&y<555){
    float centre=.001f*(560-y)+1.2f;
    float placket=abs(p.x-centre);
    float edge=15.1f+.65f*sinf(y*.032f);
    float wt=band(y,106,534,9);
    seam(m,s,placket-edge,y,{copysignf(1,p.x-centre),0,0},.86f*wt);
    m.albedo=m.albedo*(1-.09f*bell((placket-edge-2.f)/1.14f)*wt);
  }
  if(y>524&&x<93&&z>-30){
   float side=copysignf(1,p.x),dx=x-45.5f;
   // Follow the folded edges of each existing collar point.
   float line=537.5f+fabsf(dx)*.94f;
   float amt=band(x,15,84,5)*smooth(-29,-15,z);
   if(y>line-2)seam(m,s,(y-line)*.73f,x*1.35f,{(dx<0?.69f:-.69f)*side,.73f,0},amt*.72f);
  }
  if(cuff){
   float station=p.x>0?714.f:722.f;
   float around=atan2f(z+63,y-459)*36;
   for(float h:{station-3,station-61})seam(m,s,x-h,around,{copysignf(1,p.x),0,0},.83f);
   float groove=bell((x-station+63)/1.5f);
   m.albedo=m.albedo*(1-.14f*groove);
  }
 }else{
  if(y< -781&&c.z>166)c=mix(c,khaki,smooth(163,201,c.z));
  float twill=sinf((a+b)*1.58f+.4f*sinf(a*.29f));
  m.albedo=mix(c,khaki,.185f)+Vec{1,.96f,.75f}*(twill*2.2f+1.72f*grain+fiber*1.1f);
  m.tn=m.tn*.62f+Vec{.035f*grain+.031f*twill,.03f*fiber-.025f*twill,.38f};
  m.rough=.71f+.04f*fiber;
  // Tonal slant seam and rear pocket welts, without cutting the original trousers.
  if(y> -105&&y<66){
   float inside=smooth(3,36,z),off=(x-151+(.30f*y));
   float weight=band(y,-77,64,5)*inside;
   m.albedo=m.albedo*(1-.105f*bell(off/1.1f)*weight);
   seam(m,s,off+2.5f,y,{copysignf(1,p.x),.3f,0},weight*.86f);
   if(z<-98){
    float pocket=y-33+.032f*(x-90);
    float wt=band(x,48,140,2);
    m.albedo=m.albedo*(1-.165f*bell(pocket/1.1f)*wt);
    for(float h:{-4.f,2.f})seam(m,s,pocket+h,x,{0,1,0},.76f*wt);
   }
  }
  if(y< -760)seam(m,s,y+808-.084f*z,x,{0,1,0},.5f);
 }
}
