"""Append Blender accessories. No glTF re-export of the body."""
import sys
from pathlib import Path
from pack import pack,unpack
body,extras,target=map(Path,sys.argv[1:])
assert target.resolve() not in (body.resolve(),extras.resolve())
j,b=unpack(body.read_bytes())
g,d=unpack(extras.read_bytes())
assert not any(g.get(k) for k in ('textures','images','skins','animations'))
shift={k:len(j[k]) for k in ['bufferViews','accessors','materials','meshes','nodes']}
for v in g['bufferViews']:v['byteOffset']=v.get('byteOffset',0)+len(b)
for a in g['accessors']:a['bufferView']+=shift['bufferViews']
for m in g['meshes']:
    for prim in m['primitives']:
        prim['material']+=shift['materials']
        prim['indices']+=shift['accessors']
        for k in prim['attributes']:prim['attributes'][k]+=shift['accessors']
for node in g['nodes']:
    node['mesh']+=shift['meshes']
    assert 'children' not in node
for name in shift:j[name].extend(g[name])
j['scenes'][0]['nodes'].extend([n+shift['nodes'] for n in g['scenes'][0]['nodes']])
if 'extensionsUsed' in g:j['extensionsUsed']=sorted(set(j.get('extensionsUsed',[])+g['extensionsUsed']))
target.write_bytes(pack(j,b+d))
print('Combined',target,len(j['nodes']),target.stat().st_size)
