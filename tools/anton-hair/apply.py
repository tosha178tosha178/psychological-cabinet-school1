"""Reassemble the user-approved hair model from byte-exact pixel/vertex deltas.
No Blender, Meshy, stochastic processing, geometry generation or image editing."""
import copy, hashlib, io, json, lzma, struct, sys
from pathlib import Path
import numpy as np
from PIL import Image
BASE=Path(__file__).resolve().parent
M=json.loads((BASE/'manifest.json').read_text())
def sha(b): return hashlib.sha256(b).hexdigest()
def load(path):
    b=path.read_bytes()
    assert b[:4]==b'glTF' and struct.unpack_from('<I',b,8)[0]==len(b)
    l=struct.unpack_from('<I',b,12)[0]
    j=json.loads(b[20:20+l]); buf=b[28+l:]
    def view(i):
        v=j['bufferViews'][i]
        return buf[v.get('byteOffset',0):v.get('byteOffset',0)+v['byteLength']]
    return b,j,view
def delta(i):
    d=M['patches'][str(i)]
    raw=[]
    for part in d['parts']:
        b=(BASE/'parts'/part['name']).read_bytes()
        assert len(b)==part['bytes'] and sha(b)==part['sha256']
        raw.append(b)
    data=b''.join(raw)
    assert len(data)==d['bytes'] and sha(data)==d['sha256']
    return np.frombuffer(lzma.decompress(data),dtype=np.uint8)
def img_bytes(im,level):
    f=io.BytesIO();im.save(f,format='PNG',compress_level=level);return f.getvalue()
def pack(j,views,path):
    j=copy.deepcopy(j)
    buf=bytearray()
    for i,v in enumerate(j['bufferViews']):
        buf.extend(b'\0'*((-len(buf))%4))
        v['byteOffset']=len(buf);v['byteLength']=len(views[i]);buf.extend(views[i])
    buf.extend(b'\0'*((-len(buf))%4))
    j['buffers'][0]['byteLength']=len(buf)
    js=json.dumps(j,separators=(',',':'),ensure_ascii=False).encode()
    js+=b' '*((-len(js))%4)
    path.write_bytes(struct.pack('<4sII',b'glTF',2,12+8+len(js)+8+len(buf))+struct.pack('<I4s',len(js),b'JSON')+js+struct.pack('<I4s',len(buf),b'BIN\0')+buf)
def verify(path,kind,original):
    b,j,v=load(path)
    # All scene/material/accessor descriptors and non-image buffer bytes are preserved
    a=copy.deepcopy(j);o=copy.deepcopy(original)
    for k in ('bufferViews','buffers'):a.pop(k);o.pop(k)
    assert a==o, 'Changed scene/material/accessor metadata'
    images=M['images' if kind=='desktop' else 'mobile_images']
    for i,expected in M[kind+'_views'].items(): assert sha(v(int(i)))==expected
    for i,d in images.items():
        im=Image.open(io.BytesIO(v(int(i)))).convert('RGB');arr=np.asarray(im)
        assert list(arr.shape)==d['shape'] and sha(arr.tobytes())==d['sha256'], f'Pixel mismatch {kind}/{i}'
    actual=sha(b); exact=actual==M[kind+'_sha256']
    print(f'{kind}: {len(b)} bytes, SHA256={actual}, exact_file={exact}, every texture pixel and buffer verified',flush=True)
    return {'sha256':actual,'exact_file':exact,'approved_sha256':M[kind+'_sha256'],'bytes':len(b)}
def main():
    source=Path(sys.argv[1]);out=Path(sys.argv[2]);out.mkdir(parents=True,exist_ok=True)
    b,j,view=load(source);assert sha(b)==M['source_sha256'],'Wrong approved base GLB'
    image_ids={a['bufferView'] for a in j['images']}
    desktop=[];mobile=[]
    for i in range(len(j['bufferViews'])):
        raw=view(i)
        if i in image_ids:
            src=np.asarray(Image.open(io.BytesIO(raw)).convert('RGB'))
            target=np.add(src,delta(i).reshape(src.shape),dtype=np.uint8)
            d=M['images'][str(i)];assert list(target.shape)==d['shape'] and sha(target.tobytes())==d['sha256']
            im=Image.fromarray(target);desktop.append(img_bytes(im,4))
            im.thumbnail((2048,2048),Image.Resampling.LANCZOS)
            md=M['mobile_images'][str(i)]
            assert list(np.asarray(im).shape)==md['shape'] and sha(np.asarray(im).tobytes())==md['sha256'], 'Mobile resampling does not match approval'
            mobile.append(img_bytes(im,7))
        else:
            if str(i) in M['patches']:raw=np.bitwise_xor(np.frombuffer(raw,np.uint8),delta(i)).tobytes()
            assert sha(raw)==M['desktop_views'][str(i)]==M['mobile_views'][str(i)]
            desktop.append(raw);mobile.append(raw)
        print(f'buffer {i} OK',flush=True)
    high=out/'anton-8k-hair-polished.glb';low=out/'anton-hair-mobile.glb'
    pack(j,desktop,high);pack(j,mobile,low)
    result={'desktop':verify(high,'desktop',j),'mobile':verify(low,'mobile',j)}
    (out/'verified.json').write_text(json.dumps(result,indent=2))
if __name__=='__main__':main()
