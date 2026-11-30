"""Endpoint test for /identify neighbors_only, with a fake reference set and a fake database.

    python3 scripts/test_identify_neighbors_only.py

Needs torch, fastapi and httpx (the service's own imports plus the test client). It never
loads DINOv2 and never opens a database connection. Skips with exit 0 and says so when
those packages are missing.
"""

import os
import sys

try:
    import numpy as np
    import httpx  # noqa: F401
    from fastapi.testclient import TestClient
except ImportError as e:
    print(f"skipped: {e}")
    sys.exit(0)

os.environ["CLIP_DB_USER"] = "unused"
os.environ["CLIP_DB_PASS"] = "unused"
os.environ["CLIP_DB_HOST"] = "unused"
sys.argv = ["dinov2_service.py"]
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import dinov2_service as svc  # noqa: E402

fails = 0


def check(label, ok):
    global fails
    print(("ok   " if ok else "FAIL ") + label)
    if not ok:
        fails += 1


rng = np.random.default_rng(3)
N = 12
matrix = rng.normal(size=(N, 768)).astype(np.float32)
matrix /= np.linalg.norm(matrix, axis=1, keepdims=True)
resources = np.arange(100, 100 + N)
labels = np.array([1, 1, 2, 2, 2, 3, 3, 1, 2, 3, 1, 2])
svc.load_references = lambda db, space: (matrix, resources, labels)

QUERY_RESOURCE = 100  # its own vector is the query; self is excluded from the cut


class FakeCursor:
    def execute(self, sql, params=None): pass
    def fetchone(self): return (matrix[0].astype("<f4").tobytes(),)


class FakeConn:
    def cursor(self): return FakeCursor()
    def close(self): pass


svc.mysql.connector.connect = lambda **kw: FakeConn()
client = TestClient(svc.app)
base = {"db": "rs", "resource": QUERY_RESOURCE, "k": 8, "top_n": 3}

full = client.post("/identify", data=base).json()
check("default: vote runs, candidates present", len(full["candidates"]) > 0 and full["top_reference"] is not None)

for flag in ("true", "1"):
    only = client.post("/identify", data=dict(base, neighbors_only=flag)).json()
    check(f"neighbors_only={flag}: candidates empty, no top reference",
          only["candidates"] == [] and only["top_reference"] is None and only["top_similarity"] == 0.0)
    check(f"neighbors_only={flag}: neighbours identical to the default response",
          only["neighbors"] == full["neighbors"] and len(only["neighbors"]) == 8)
    check(f"neighbors_only={flag}: self excluded, reference_count kept",
          QUERY_RESOURCE not in [n["resource"] for n in only["neighbors"]]
          and only["reference_count"] == N)

off = client.post("/identify", data=dict(base, neighbors_only="false")).json()
check("neighbors_only=false behaves as the default", off == full)

calls = []
real_vote = svc.vote
svc.vote = lambda *a, **kw: calls.append(1) or real_vote(*a, **kw)
client.post("/identify", data=dict(base, neighbors_only="true"))
check("neighbors_only=true never calls vote()", calls == [])
client.post("/identify", data=base)
check("default still calls vote()", calls == [1])

print("\nFAILED %d" % fails if fails else "\nall checks passed")
sys.exit(1 if fails else 0)
