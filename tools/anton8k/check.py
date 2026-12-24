import sys,json,hashlib,struct
from pathlib import Path
from pack import unpack,digest,SOURCE
s,t=map(Path,sys.argv[1:])
assert digest(s.read_bytes())==SOURCE
a,b=unpack(s.read_bytes());j,d=unpack(t.read_bytes())
assert a['accessors']==j['accessors'][:4] and a['bufferViews'][:4]==j['bufferViews'][:4]
assert b[:15485216]==d[:15485216] and j['nodes'][0]['matrix']==a['nodes'][0]['matrix']
assert j['meshes'][0]==a['meshes'][0] and len(j['nodes'])==9
for view in j['bufferViews']:assert view.get('byteOffset',0)+view['byteLength']<=len(d)
for im,size in zip(j['images'],[8192,4096,4096],strict=True):
    v=j['bufferViews'][im['bufferView']]
    assert struct.unpack_from('>2I',d,v['byteOffset']+16)==(size,size)
p=list(struct.iter_unpack('<fff',b[6283680:9734256]))
marks={}
for name,x,y in [('iris_L',-42.65,761.25),('iris_R',42.45,761.45),('outer_L',-57,760),('outer_R',58,760),('inner_L',-23,758),('inner_R',22,758),('nose',0,720),('mouth',0,683),('chin',0,620),('brow_L',-46,785),('brow_R',46,785)]:
    k=min((k for k,q in enumerate(p) if q[2]>.03),key=lambda k:(p[k][0]*1000-x)**2+(p[k][1]*1000-y)**2)
    marks[name]=dict(vertex=k,before=p[k],after=struct.unpack_from('<fff',d,6283680+12*k))
print(json.dumps(dict(source_blob=SOURCE,file_sha256=hashlib.sha256(t.read_bytes()).hexdigest(),unchanged_vertices=len(p),triangles=sum(j['accessors'][pr['indices']]['count']//3 for m in j['meshes'] for pr in m['primitives']),landmark_proxies=marks),indent=2))
