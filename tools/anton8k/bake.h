void bake(int w,string dir,bool facialTest){
 int count=w*w;
 vector<RGB> a=w==8192?base:orm,b=w==8192?vector<RGB>():bump;
 vector<int> owner(count,-1);size_t overlap=0,covered=0;
 auto coord=[w](int i){return UV{uv[i].u*w,uv[i].v*w};};
 for(int t=0;t<nt;t++){
  auto [i,j,k]=tri[t];
  if(facialTest && max({p[i].y,p[j].y,p[k].y})<575)continue;
  raster(coord(i),coord(j),coord(k),w,w,[&](int pixel,float l,float v,float u){
   if(owner[pixel]>=0){
    if(min({l,v,u})>.0001f)overlap++;
   }else covered++;
   owner[pixel]=t;
  });
 }
 cout<<"width "<<w<<", coverage "<<covered<<", duplicate interiors "<<overlap<<endl;
 #pragma omp parallel for schedule(dynamic,32)
 for(int y=0;y<w;y++)for(int x=0;x<w;x++){
  int pixel=y*w+x,t=owner[pixel];if(t<0)continue;
  auto [i,j,k]=tri[t];
  UV q=coord(i),r=coord(j),s=coord(k);
  float X=x+.5f-q.u,Y=y+.5f-q.v,U=r.u-q.u,V=r.v-q.v,R=s.u-q.u,S=s.v-q.v,den=U*S-R*V;
  float v=(X*S-Y*R)/den,u=(Y*U-X*V)/den,l=1-v-u;
  Vec N=(nrm[i]*l+nrm[j]*v+nrm[k]*u).unit();
  Vec T=((p[j]-p[i])*S-(p[k]-p[i])*V)/den;T=(T-N*T.dot(N)).unit();
  Surface surf{p[i]*l+p[j]*v+p[k]*u,N,T,N.cross(T)};
  int idx=w==8192?pixel:2*y*8192+2*x;
  int small=w==4096?pixel:(y/2)*4096+x/2;
  Vec raw=base[idx];
  if(w==4096)raw=(raw+baseAt(idx+1)+baseAt(idx+8192)+baseAt(idx+8193))*.25f;
  Pbr m{raw,orm[small].g/255.f,orm[small].b/255.f,(Vec(bump[small])/127.5f-Vec{1,1,1}).unit()};
  shade(m,surf,idx);
  if(w==8192)a[pixel]=rgb(m.albedo);
  else{
   a[pixel]={orm[pixel].r,bytef(m.rough*255),bytef(m.metal*255)};
   b[pixel]=rgb((m.tn.unit()+Vec{1,1,1})*127.5f);
  }
 }
 // Pad only the seam gutters; do not overwrite a texel belonging to an island.
 for(int pass=1;pass<=(w==8192?5:3);pass++){
  #pragma omp parallel for schedule(static)
  for(int y=1;y<w-1;y++)for(int i=y*w+1;i<(y+1)*w-1;i++){
   if(owner[i]!=-1)continue;
   for(int j:{i-w,i+w,i-1,i+1,i-w-1,i+w+1,i-w+1,i+w-1}){
    if(owner[j]>=0){a[i]=a[j];if(w==4096)b[i]=b[j];break;}
   }
  }
  for(int i=w+1;i<count-w-1;i++)if(owner[i]==-1){
   for(int j:{i-w,i+w,i-1,i+1,i-w-1,i+w+1,i-w+1,i+w-1})
    if(owner[j]>=0){owner[i]=-2;break;}
  }
  for(auto &t:owner)if(t==-2)t=nt;
 }
 if(w==8192)save(dir+"/color.raw",a);
 else{save(dir+"/orm.raw",a);save(dir+"/normal.raw",b);}
}
int main(int argc,char**argv){
 if(argc<3)return 2;
 mesh(argv[1]);string d=argv[2];
 base=load<RGB>(d+"/0.rgb",8192*8192);orm=load<RGB>(d+"/1.rgb",4096*4096);bump=load<RGB>(d+"/2.rgb",4096*4096);
 bake(8192,d,argc>3);bake(4096,d,argc>3);
}
