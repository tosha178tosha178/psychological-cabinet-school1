"""Repack only texture views; retain the complete original geometry buffer."""
import sys, json, struct, hashlib, subprocess, shutil, os
from pathlib import Path
SOURCE='46f241d995113a40deda5618d5cbf9d75d4bb083'
def digest(b):
    return hashlib.sha1(f'blob {len(b)}\0'.encode()+b).hexdigest()
def unpack(data):
    assert struct.unpack_from('<4sII',data)==(b'glTF',2,len(data))
    n=struct.unpack_from('<I',data,12)[0]
    return json.loads(data[20:20+n]),data[28+n:]
def pad(buf,c=b'\0'):
    return buf+c*((-len(buf))%4)
def pack(j,buf):
    j['buffers'][0]['byteLength']=len(buf)
    blob=pad(json.dumps(j,separators=(',',':'),ensure_ascii=False).encode(),b' ')
    buf=pad(buf)
    return struct.pack('<4sIII4s',b'glTF',2,len(blob)+len(buf)+28,len(blob),b'JSON')+blob+struct.pack('<I4s',len(buf),b'BIN\0')+buf
def convert(*args):
    subprocess.run([shutil.which("magick") or 'convert',*args],check=True)
def main(arg):
    op,source,directory,*args=arg
    data=Path(source).read_bytes()
    if digest(data)!=SOURCE:raise ValueError("Wrong Anton source file")
    j,buf=unpack(data);d=Path(directory);d.mkdir(exist_ok=True,parents=True)
    assert len(data)-len(buf)==2340
    start=j['bufferViews'][4]['byteOffset']
    if op=='extract':
        for i,k in enumerate(j['bufferViews'][4:7]):
            v=k['byteOffset'];tmp=d/f'{i}.jpg'
            tmp.write_bytes(buf[v:v+k['byteLength']])
            convert(str(tmp),'-depth','8','rgb:'+str(d/f'{i}.rgb'))
        return
    target=Path(args[0]);assert target.resolve()!=Path(source).resolve()
    binary=bytearray(buf[:start])
    for i,channel in enumerate(('color','orm','normal')):
        size=8192 if i==0 else 4096
        raw=d/(channel+'.raw');assert raw.stat().st_size==3*size**2
        png=d/(channel+'.png')
        if not png.exists() or raw.stat().st_mtime>png.stat().st_mtime:
            convert('-size',f'{size}x{size}','-depth','8','rgb:'+str(raw),'-strip','-define','png:compression-level='+os.getenv('LEVEL','4'),'-define','png:compression-filter=1','PNG24:'+str(png))
        b=png.read_bytes()
        j['images'][i].update(name=['Albedo 8K','Roughness G • Metallic B','Normal +Y'][i],mimeType='image/png')
        j['bufferViews'][4+i].update(byteOffset=len(binary),byteLength=len(b))
        binary.extend(pad(b))
    j['nodes'][0]['name']='Anton | original surface'
    j['materials'][0]['name']='Anton | corrected atlas'
    j['asset']['extras']={'sourceBlob':SOURCE,'originalVertexDataBytes':start}
    target.write_bytes(pack(j,binary))
    assert unpack(target.read_bytes())[1][:start]==buf[:start]
    print('Packed',target,target.stat().st_size)
if __name__=='__main__':main(sys.argv[1:])
