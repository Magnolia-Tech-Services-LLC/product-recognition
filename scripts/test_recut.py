"""Tests for POST /recut: prompt validation, the SAM step with a fake model, the endpoint.

    python3 scripts/test_recut.py

Needs numpy and Pillow; the endpoint checks also need torch, fastapi and httpx (the service's
own imports plus the test client). SAM is never loaded: a stand-in is placed in _models.
Skips with exit 0 and says so when a needed package is missing.
"""

import base64
import io
import json
import os
import sys
import tempfile

try:
    import numpy as np
    from PIL import Image
except ImportError as e:
    print(f"skipped: {e}")
    sys.exit(0)

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import segment_products as sp  # noqa: E402

fails = 0


def check(label, ok):
    global fails
    print(("ok   " if ok else "FAIL ") + label)
    if not ok:
        fails += 1


def rejects(raw):
    try:
        sp.parse_prompt(raw)
    except ValueError:
        return True
    return False


# --- prompt validation -------------------------------------------------------------------------
BOX = [0.1, 0.2, 0.5, 0.6]
ok = sp.parse_prompt(json.dumps({"v": 1, "box": BOX, "points": []}))
check("prompt: a valid box parses", ok["box"] == BOX and ok["points"] == [])
ok = sp.parse_prompt({"v": 1, "box": None, "points": [{"x": 0.5, "y": 0.5, "label": 1}]})
check("prompt: one include point and no box parses", ok["box"] is None and ok["points"] == [(0.5, 0.5, 1)])
check("prompt: box null with no points is rejected", rejects({"v": 1, "box": None, "points": []}))
check("prompt: only an exclude point is rejected", rejects({"v": 1, "points": [{"x": .5, "y": .5, "label": 0}]}))
check("prompt: a box with an exclude point is fine",
      not rejects({"v": 1, "box": BOX, "points": [{"x": .2, "y": .3, "label": 0}]}))
check("prompt: wrong or missing version is rejected",
      rejects({"v": 2, "box": BOX}) or rejects({"box": BOX}))
check("prompt: version 2 rejected", rejects({"v": 2, "box": BOX}))
check("prompt: boolean version rejected", rejects({"v": True, "box": BOX}))
check("prompt: not JSON rejected", rejects("{nope"))
check("prompt: a JSON list rejected", rejects("[1]"))
check("prompt: inverted box rejected", rejects({"v": 1, "box": [0.5, 0.2, 0.1, 0.6]}))
check("prompt: tiny box rejected", rejects({"v": 1, "box": [0.1, 0.1, 0.105, 0.5]}))
check("prompt: out of range rejected", rejects({"v": 1, "box": [0.1, 0.1, 1.2, 0.5]}))
check("prompt: negative rejected", rejects({"v": 1, "box": [-0.1, 0.1, 0.5, 0.5]}))
check("prompt: NaN rejected", rejects('{"v":1,"box":[0.1,0.1,NaN,0.5]}'))
check("prompt: infinity rejected", rejects('{"v":1,"box":[0.1,0.1,Infinity,0.5]}'))
check("prompt: string coordinate rejected", rejects({"v": 1, "box": ["0.1", 0.1, 0.5, 0.5]}))
check("prompt: short box rejected", rejects({"v": 1, "box": [0.1, 0.1, 0.5]}))
check("prompt: bad label rejected", rejects({"v": 1, "points": [{"x": .5, "y": .5, "label": 2}]}))
check("prompt: boolean label rejected", rejects({"v": 1, "points": [{"x": .5, "y": .5, "label": True}]}))
check("prompt: missing point coordinate rejected", rejects({"v": 1, "points": [{"x": .5, "label": 1}]}))
many = [{"x": .5, "y": .5, "label": 1}] * 33
check("prompt: 33 points rejected", rejects({"v": 1, "points": many}))
check("prompt: 32 points accepted", not rejects({"v": 1, "points": many[:32]}))

# --- the shared prompt table ---------------------------------------------------------------------
# KEEP IDENTICAL to $he_prompt_cases in scripts/product_recognition_selfcheck_human_edit.php: PHP
# pr_recut_parse_prompt and segment_products.parse_prompt must accept and reject the same prompts, and
# that selfcheck reads the lines between the markers below and fails when the two tables differ.
# One case per line: (label, JSON text, valid). JSON text uses double quotes only.
# PROMPT-CASES-BEGIN
PROMPT_CASES = [
    ("box only", '{"v":1,"box":[0.1,0.2,0.5,0.6],"points":[]}', True),
    ("box, points key absent", '{"v":1,"box":[0.1,0.2,0.5,0.6]}', True),
    ("box, points null", '{"v":1,"box":[0.1,0.2,0.5,0.6],"points":null}', True),
    ("box with integer corners", '{"v":1,"box":[0,0,1,1]}', True),
    ("unknown extra key is ignored", '{"v":1,"box":[0.1,0.2,0.5,0.6],"extra":1}', True),
    ("one include point, box null", '{"v":1,"box":null,"points":[{"x":0.5,"y":0.5,"label":1}]}', True),
    ("one include point, box absent", '{"v":1,"points":[{"x":0.5,"y":0.5,"label":1}]}', True),
    ("box plus exclude point", '{"v":1,"box":[0.1,0.2,0.5,0.6],"points":[{"x":0.2,"y":0.3,"label":0}]}', True),
    ("include and exclude points, no box", '{"v":1,"points":[{"x":0.2,"y":0.3,"label":0},{"x":0.4,"y":0.4,"label":1}]}', True),
    ("no box, no points", '{"v":1,"box":null,"points":[]}', False),
    ("only an exclude point", '{"v":1,"points":[{"x":0.5,"y":0.5,"label":0}]}', False),
    ("version 2", '{"v":2,"box":[0.1,0.2,0.5,0.6]}', False),
    ("version missing", '{"box":[0.1,0.2,0.5,0.6]}', False),
    ("version true", '{"v":true,"box":[0.1,0.2,0.5,0.6]}', False),
    ("version as string", '{"v":"1","box":[0.1,0.2,0.5,0.6]}', False),
    ("version as float", '{"v":1.0,"box":[0.1,0.2,0.5,0.6]}', False),
    ("not JSON", '{nope', False),
    ("JSON list", '[1]', False),
    ("JSON scalar", '5', False),
    ("JSON null", 'null', False),
    ("inverted box", '{"v":1,"box":[0.5,0.2,0.1,0.6]}', False),
    ("tiny box", '{"v":1,"box":[0.1,0.1,0.105,0.5]}', False),
    ("pixel coordinates, not fractions", '{"v":1,"box":[10,20,300,400]}', False),
    ("coordinate above 1", '{"v":1,"box":[0.1,0.1,1.2,0.5]}', False),
    ("negative coordinate", '{"v":1,"box":[-0.1,0.1,0.5,0.5]}', False),
    ("NaN", '{"v":1,"box":[0.1,0.1,NaN,0.5]}', False),
    ("Infinity", '{"v":1,"box":[0.1,0.1,Infinity,0.5]}', False),
    ("string coordinate", '{"v":1,"box":["0.1",0.1,0.5,0.5]}', False),
    ("null coordinate", '{"v":1,"box":[null,0.1,0.5,0.5]}', False),
    ("boolean coordinate", '{"v":1,"box":[true,0.1,0.5,0.5]}', False),
    ("box with 3 numbers", '{"v":1,"box":[0.1,0.1,0.5]}', False),
    ("box with 5 numbers", '{"v":1,"box":[0.1,0.1,0.5,0.6,0.7]}', False),
    ("box as an object", '{"v":1,"box":{"a":0.1,"b":0.1,"c":0.5,"d":0.6}}', False),
    ("box as a string", '{"v":1,"box":"0.1,0.1,0.5,0.6"}', False),
    ("points as an object", '{"v":1,"points":{"a":{"x":0.5,"y":0.5,"label":1}}}', False),
    ("point that is not an object", '{"v":1,"points":[[0.5,0.5,1]]}', False),
    ("point label 2", '{"v":1,"points":[{"x":0.5,"y":0.5,"label":2}]}', False),
    ("point label true", '{"v":1,"points":[{"x":0.5,"y":0.5,"label":true}]}', False),
    ("point label 1.0", '{"v":1,"points":[{"x":0.5,"y":0.5,"label":1.0}]}', False),
    ("point label missing", '{"v":1,"points":[{"x":0.5,"y":0.5}]}', False),
    ("point x missing", '{"v":1,"points":[{"y":0.5,"label":1}]}', False),
    ("point x above 1", '{"v":1,"points":[{"x":1.5,"y":0.5,"label":1}]}', False),
]
# PROMPT-CASES-END
for label, text, valid in PROMPT_CASES:
    check(f"prompt table: {label} is {'accepted' if valid else 'rejected'}", rejects(text) != valid)

# --- recut with a fake SAM ---------------------------------------------------------------------
W, H = 200, 100
tmpdir = tempfile.mkdtemp()
IMG = os.path.join(tmpdir, "frame.png")
Image.fromarray(np.full((H, W, 3), 90, np.uint8)).save(IMG)


class FakeData:
    def __init__(self, arr): self.arr = arr
    def __len__(self): return len(self.arr)
    def __getitem__(self, i): return FakeTensor(self.arr[i])


class FakeTensor:
    def __init__(self, a): self.a = a
    def cpu(self): return self
    def numpy(self): return self.a


class FakeResult:
    def __init__(self, mask):
        self.masks = None if mask is None else type("M", (), {"data": FakeData(np.array([mask], np.float32))})()


class FakeSAM:
    """Records the call and answers with a rectangle mask (x 40..99, y 20..59 inclusive)."""
    def __init__(self, mask="rect"):
        self.calls, self.mask = [], mask

    def predict(self, path, **kw):
        self.calls.append(kw)
        if isinstance(self.mask, np.ndarray) or self.mask is None:
            m = self.mask
        elif self.mask == "rect":
            m = np.zeros((H, W), np.float32); m[20:60, 40:100] = 1.0
        elif self.mask == "tiny":
            m = np.zeros((H, W), np.float32); m[5:7, 5:7] = 1.0
        return [FakeResult(m)]


sp._models.clear()
sp._models["sam"] = fake = FakeSAM()
res = sp.recut(IMG, {"v": 1, "box": [0.2, 0.2, 0.5, 0.6],
                     "points": [{"x": 0.3, "y": 0.4, "label": 1}, {"x": 0.45, "y": 0.5, "label": 0}]})
check("recut: bbox is the mask extent as fractions rounded to 4",
      res["bbox"] == [round(40 / W, 4), round(20 / H, 4), round(99 / W, 4), round(59 / H, 4)])
png = Image.open(io.BytesIO(res["png"]))
alpha = np.array(png)[..., 3]
check("recut: PNG is the 4px-padded crop (same _cutout_png as /segment)",
      png.mode == "RGBA" and png.size == (99 + 4 - (40 - 4), 59 + 4 - (20 - 4)))
inner = alpha[4:-4, 4:-4]
check("recut: PNG alpha is opaque inside the mask and clear in the padding",
      inner[:-1, :-1].min() == 255 and alpha[0, :].max() == 0 and alpha[:, 0].max() == 0)
kw = fake.calls[0]
check("recut: box and points reach SAM in one call, in pixels",
      kw["bboxes"] == [[0.2 * W, 0.2 * H, 0.5 * W, 0.6 * H]]
      and kw["points"] == [[[0.3 * W, 0.4 * H], [0.45 * W, 0.5 * H]]])
check("recut: the exclude point is label 0, include 1 (shape 1 x k)", kw["labels"] == [[1, 0]])

fake.calls.clear()
sp.recut(IMG, {"v": 1, "points": [{"x": 0.5, "y": 0.5, "label": 1}]})
check("recut: a point-only prompt sends no bboxes", "bboxes" not in fake.calls[0])
fake.calls.clear()
sp.recut(IMG, {"v": 1, "box": BOX})
check("recut: a box-only prompt sends no points", "points" not in fake.calls[0] and "labels" not in fake.calls[0])

# A wide mask is kept whole: no _split_if_wide / _is_cartish on a human prompt.
sp._split_if_wide = sp._is_cartish = lambda *a, **k: (_ for _ in ()).throw(AssertionError("must not run"))
wide = np.zeros((H, W), np.float32); wide[85:100, 0:200] = 1.0   # wide, on the ground, left edge: cart-like
sp._models["sam"] = FakeSAM(wide)
r2 = sp.recut(IMG, {"v": 1, "box": BOX})
check("recut: a wide cart-like mask is returned whole", r2["bbox"] == [0.0, 0.85, 0.995, 0.99])

for label, mask in (("none", None), ("all zero", np.zeros((H, W), np.float32)), ("tiny", "tiny")):
    sp._models["sam"] = FakeSAM(mask)
    try:
        sp.recut(IMG, {"v": 1, "box": BOX})
        got = False
    except sp.EmptyMask:
        got = True
    check(f"recut: an empty mask ({label}) raises EmptyMask", got)
check("recut: EmptyMask is a ValueError", issubclass(sp.EmptyMask, ValueError))

# A bad prompt fails before SAM runs.
sp._models["sam"] = FakeSAM()
try:
    sp.recut(IMG, {"v": 1, "points": []}); got = False
except ValueError:
    got = True
check("recut: an invalid prompt raises ValueError and never calls SAM", got and not sp._models["sam"].calls)

# --- endpoint ------------------------------------------------------------------------------------
try:
    import torch  # noqa: F401
    import httpx  # noqa: F401
    from fastapi.testclient import TestClient
except ImportError as e:
    print(f"skipped endpoint checks: {e}")
    print("\nFAILED %d" % fails if fails else "\nall checks passed")
    sys.exit(1 if fails else 0)

for k in ("CLIP_DB_USER", "CLIP_DB_PASS", "CLIP_DB_HOST"):
    os.environ[k] = "unused"
sys.argv = ["dinov2_service.py"]
try:
    import dinov2_service as svc
except ImportError as e:
    print(f"skipped endpoint checks: {e}")
    print("\nFAILED %d" % fails if fails else "\nall checks passed")
    sys.exit(1 if fails else 0)

sp._models["sam"] = FakeSAM()
client = TestClient(svc.app)
buf = io.BytesIO(); Image.open(IMG).save(buf, "PNG")
files = {"image": ("frame.png", buf.getvalue(), "image/png")}
good = json.dumps({"v": 1, "box": BOX})
before = set(os.listdir(tempfile.gettempdir()))

r = client.post("/recut", files=files, data={"prompt": good})
body = r.json()
check("endpoint: 200 with bbox, png_base64 and model",
      r.status_code == 200 and body["model"] == "sam2_t" and len(body["bbox"]) == 4
      and base64.b64decode(body["png_base64"])[:4] == b"\x89PNG")
check("endpoint: bad prompt is 422", client.post("/recut", files=files, data={"prompt": "{}"}).status_code == 422)
check("endpoint: non-JSON prompt is 422", client.post("/recut", files=files, data={"prompt": "x"}).status_code == 422)
check("endpoint: missing prompt is rejected", client.post("/recut", files=files).status_code in (400, 422))
sp._models["sam"] = FakeSAM(np.zeros((H, W), np.float32))
check("endpoint: an empty mask is 422", client.post("/recut", files=files, data={"prompt": good}).status_code == 422)

real_prompt = sp._sam_prompt
sp._sam_prompt = lambda *a, **k: (_ for _ in ()).throw(RuntimeError("boom"))
sp._models["sam"] = FakeSAM()
check("endpoint: an unexpected error is 500 with no detail leak",
      (lambda x: x.status_code == 500 and "boom" not in x.text)(client.post("/recut", files=files, data={"prompt": good})))
sp._sam_prompt = lambda *a, **k: (_ for _ in ()).throw(ValueError("secret internal"))
sp._models["sam"] = FakeSAM()
check("endpoint: an unexpected ValueError is 500 with no detail leak",
      (lambda x: x.status_code == 500 and "secret" not in x.text)(client.post("/recut", files=files, data={"prompt": good})))
sp._sam_prompt = real_prompt

orig_loaded = sp._sam_loaded
def unavailable(): raise sp.SegmenterUnavailable("no weights")
sp._sam_loaded = unavailable
check("endpoint: SAM unavailable is 503", client.post("/recut", files=files, data={"prompt": good}).status_code == 503)
sp._sam_loaded = orig_loaded

check("endpoint: the temp file is removed",
      not [f for f in set(os.listdir(tempfile.gettempdir())) - before if f.endswith(".png") and f.startswith("tmp")])
check("endpoint: runs under the torch lock",
      "with _torch_lock" in open(svc.__file__).read().split("def recut_endpoint")[1].split("if __name__")[0])
check("endpoint: the lock is free afterwards", svc._torch_lock.acquire(blocking=False) and not svc._torch_lock.release())

print("\nFAILED %d" % fails if fails else "\nall checks passed")
sys.exit(1 if fails else 0)
