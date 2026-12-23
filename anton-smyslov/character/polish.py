import bpy, pathlib, json, struct
from mathutils import Vector
root = pathlib.Path("psyspace/anton-smyslov-media")
src = root / "anton-expressive.glb"
out = pathlib.Path("out/anton-polish")
out.mkdir(parents=True, exist_ok=True)
bpy.ops.wm.read_factory_settings(use_empty=True)
bpy.ops.import_scene.gltf(filepath=str(src.resolve()))
def signature():
    return (sorted(b.name for o in bpy.data.objects if o.type == 'ARMATURE' for b in o.data.bones), sorted((o.name, k.name) for o in bpy.data.objects if o.type == 'MESH' and o.data.shape_keys for k in o.data.shape_keys.key_blocks))
before = signature()
assert before[0] and before[1], "Missing rig or expressions"
for obj in bpy.data.objects:
    if obj.type != 'MESH': continue
    for p in obj.data.polygons: p.use_smooth = True
for mat in bpy.data.materials:
    if not mat.use_nodes: continue
    for n in mat.node_tree.nodes:
        if n.type != 'BSDF_PRINCIPLED': continue
        name = mat.name.lower()
        if any(s in name for s in ('skin','face','ear','hand')):
            rough = .59
        elif any(s in name for s in ('hair','brow')):
            rough = .49
        elif any(s in name for s in ('shirt','fabric','trouser','pants','collar')):
            rough = .76
        else: continue
        socket = n.inputs.get('Roughness')
        if socket and not socket.is_linked: socket.default_value = rough
        socket = n.inputs.get('Metallic')
        if socket and not socket.is_linked: socket.default_value = 0
assert signature() == before
dest = out / 'anton-expressive.glb'
bpy.ops.export_scene.gltf(filepath=str(dest.resolve()), export_format='GLB', export_animations=True, export_morph=True, export_skins=True)
bpy.ops.wm.read_factory_settings(use_empty=True)
bpy.ops.import_scene.gltf(filepath=str(dest.resolve()))
after = signature()
assert sorted(before[0]) == sorted(after[0]), 'Bone mismatch'
assert sorted(k for _,k in before[1]) == sorted(k for _,k in after[1]), 'Morph mismatch'
print('Verified bones and morphs:', len(after[0]),len(after[1]))
