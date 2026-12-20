"""Verify the mobile GLB bundle without importing Blender."""
import hashlib
import json
import re
from pathlib import Path
import struct
import sys

site = Path(__file__).resolve().parents[2] / "psyspace"
media = site / "anton-smyslov-media"
published = sys.argv[1:] == ["--published"]
data = (media / "anton.glb" if published else Path(sys.argv[1])).read_bytes()
magic, version, size, length, kind = struct.unpack_from("<4sIII4s", data)
assert (magic, version, size, kind) == (b"glTF", 2, len(data), b"JSON")
model = json.loads(data[20:20+length])
binary_size, kind = struct.unpack_from("<I4s", data, 20+length)
assert kind == b"BIN\0" and 28 + length + binary_size == size
assert len(model["buffers"]) == 1 and "uri" not in model["buffers"][0]
assert model["images"] and all("bufferView" in image for image in model["images"])
assert all(v.get("byteOffset", 0) + v["byteLength"] <= binary_size for v in model["bufferViews"])
assert len(model["skins"][0]["joints"]) >= 19
assert {"Head", "Portrait", "Ears", "Watch", "Shirt", "Trousers", "Hand.L", "Hand.R"} <= {n.get("name") for n in model["nodes"]}
assert any(a["name"] == "Calm" and a["channels"] for a in model["animations"])
if published:
    tag = hashlib.sha1(b"blob %d\0" % size + data).hexdigest()[:8]
    assert "anton.glb?v=" + tag in (media / "live-preview.js").read_text()
    assert re.search(r"live-preview\.js\?v=[0-9a-f]{8,40}(?=\")", (site / "anton-smyslov.html").read_text()), "Viewer must have an independent cache version"
print("OK", size, "bytes,", len(model["meshes"]), "meshes,", len(model["skins"][0]["joints"]), "joints")
