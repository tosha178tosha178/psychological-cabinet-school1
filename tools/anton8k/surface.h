#pragma once
#include <bits/stdc++.h>
using namespace std;
struct Vec {
 float x,y,z;
 Vec operator+(Vec b)const{return {x+b.x,y+b.y,z+b.z};}
 Vec operator-(Vec b)const{return {x-b.x,y-b.y,z-b.z};}
 Vec operator*(float f)const{return {x*f,y*f,z*f};}
 Vec operator/(float f)const{return *this*(1/f);}
 float dot(Vec b)const{return x*b.x+y*b.y+z*b.z;}
 Vec cross(Vec b)const{return {y*b.z-z*b.y,z*b.x-x*b.z,x*b.y-y*b.x};}
 float len()const{return sqrtf(dot(*this));}
 Vec unit()const{return *this/max(1e-10f,len());}
};
struct RGB{unsigned char r,g,b; operator Vec()const{return {float(r),float(g),float(b)};}};
inline float sat(float x){return min(1.f,max(0.f,x));}
inline unsigned char bytef(float v){return (unsigned char)min(255.f,max(0.f,v+.5f));}
inline RGB rgb(Vec v){return {bytef(v.x),bytef(v.y),bytef(v.z)};}
float smooth(float a,float b,float x){float t=sat((x-a)/(b-a));return t*t*(3-2*t);}
template<class T> T mix(T a,T b,float s){return a+(b-a)*s;}
struct UV{float u,v;};
struct Tri{int a,b,c;};
template<class T>vector<T> load(string f,size_t n,size_t off=0){
 ifstream in(f,ios::binary);in.seekg(off);vector<T> a(n);in.read((char*)a.data(),n*sizeof(T));assert(in);return a;
}
template<class T>void save(string f,const vector<T>&a){ofstream out(f,ios::binary);out.write((char*)a.data(),a.size()*sizeof(T));assert(out);}
const int nv=287548,nt=523640;
vector<Vec> p,nrm;vector<UV> uv;vector<Tri> tri;
void mesh(string file){
 constexpr int base=2340;
 p=load<Vec>(file,nv,base+6283680);nrm=load<Vec>(file,nv,base+12034640);uv=load<UV>(file,nv,base+9734256);tri=load<Tri>(file,nt,base);
 for(auto &v:p)v=v*1000.f;
}
template<class Func> void raster(UV a,UV b,UV c,int w,int h,Func fn){
 int x0=max(0,int(ceil(min({a.u,b.u,c.u})-.5))),x1=min(w-1,int(floor(max({a.u,b.u,c.u})-.5)));
 int y0=max(0,int(ceil(min({a.v,b.v,c.v})-.5))),y1=min(h-1,int(floor(max({a.v,b.v,c.v})-.5)));
 if(x1<x0||y1<y0)return;
 double bx=b.u-a.u,cx=c.u-a.u,by=b.v-a.v,cy=c.v-a.v;
 double den=bx*cy-cx*by;if(fabs(den)<1e-10)return;
 for(int y=y0;y<=y1;y++)for(int x=x0;x<=x1;x++){
 double dx=x+.5-a.u,dy=y+.5-a.v,v=(dx*cy-dy*cx)/den,k=(dy*bx-dx*by)/den,u=1-v-k;
 if(min({u,v,k})>=-1e-8)fn(x+y*w,float(u),float(v),float(k));
 }
}
