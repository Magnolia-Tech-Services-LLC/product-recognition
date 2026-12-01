"""Lifestyle product instances: YOLO-World proposes a cluster, SAM2 refines, wide
masks are split so two bags on a cart become two regions.

Used by POST /segment. Lazy-loads weights on first call.
"""
from __future__ import annotations

import io
import json
import math
import os
import threading

import numpy as np
from PIL import Image

_lock = threading.Lock()
_models = {}
# Load failure (typically missing CLIP). Later /segment calls raise immediately
# so ultralytics does not git-AutoUpdate on every request.
_unavailable: str | None = None


class SegmenterUnavailable(Exception):
    """YOLO-World extras missing or failed to import. Cached per process."""


class EmptyMask(ValueError):
    """The prompt produced no usable mask (empty, or under 0.1% of the image)."""


# SAM-only load failure, kept apart from _unavailable: a missing CLIP breaks
# /segment but must not take /recut down with it.
_sam_unavailable: str | None = None


def _class_list(raw: str | None = None) -> list[str]:
    source = (raw or "").strip() or os.getenv("SEGMENT_CLASSES", "product")
    names = [c.strip() for c in source.split(",") if c.strip()]
    return names or ["product"]


def _weight(name: str, env: str) -> str:
    """Local path only. A bare name makes ultralytics download into /app."""
    for path in (os.getenv(env), f"/app/weights/{name}"):
        if path and os.path.isfile(path):
            return path
    raise FileNotFoundError(
        f"{name} not found (set {env} or place it in /app/weights)"
    )


def _sam_loaded():
    """Load SAM2 only (no YOLO-World, no CLIP). Caller holds _lock."""
    global _sam_unavailable
    os.environ.setdefault("YOLO_OFFLINE", "true")
    os.environ.setdefault("YOLO_AUTOINSTALL", "false")
    if _sam_unavailable is not None:
        raise SegmenterUnavailable(_sam_unavailable)
    if "sam" not in _models:
        try:
            sam_path = _weight("sam2_t.pt", "SAM_WEIGHTS")
            from ultralytics import SAM

            print("Loading SAM2-tiny for recut...")
            _models["sam"] = SAM(sam_path)
        except Exception as e:
            _sam_unavailable = str(e)
            print(f"SAM unavailable: {e}")
            raise SegmenterUnavailable(_sam_unavailable) from e


def _models_loaded(classes: list[str]):
    global _unavailable
    os.environ.setdefault("YOLO_OFFLINE", "true")
    os.environ.setdefault("YOLO_AUTOINSTALL", "false")
    if _unavailable is not None:
        raise SegmenterUnavailable(_unavailable)
    try:
        # YOLO-World set_classes does `import clip`. Fail here so a miss does
        # not materialise YOLO+SAM (~2–3 GiB) on top of DINOv2.
        import clip
        if "yolo" not in _models:
            yolo_path = _weight("yolov8s-worldv2.pt", "YOLO_WEIGHTS")
            from ultralytics import SAM, YOLOWorld

            print("Loading YOLO-World + SAM2-tiny for lifestyle segmentation...")
            _models["yolo"] = YOLOWorld(yolo_path)
            if "sam" not in _models:   # /recut may have loaded it already
                _models["sam"] = SAM(_weight("sam2_t.pt", "SAM_WEIGHTS"))
            print("Lifestyle segmenter loaded.")
    except Exception as e:
        # Keep a SAM that /recut already loaded: only the lifestyle detector failed.
        _models.pop("yolo", None)
        _unavailable = str(e)
        print(f"Segmenter unavailable: {e}")
        raise SegmenterUnavailable(_unavailable) from e
    _models["yolo"].set_classes(classes)


def _first_mask(r, w: int, h: int) -> np.ndarray | None:
    """First SAM mask of a result as a bool (h, w) array, or None."""
    if r.masks is None or len(r.masks.data) == 0:
        return None
    mask = r.masks.data[0].cpu().numpy()
    if mask.shape[0] != h or mask.shape[1] != w:
        return np.array(
            Image.fromarray((mask * 255).astype(np.uint8)).resize((w, h), Image.NEAREST)
        ) > 127
    return mask > 0.5


def _sam_box(image_path: str, bb: list[float], w: int, h: int) -> np.ndarray | None:
    r = _models["sam"].predict(image_path, bboxes=[list(map(float, bb))], verbose=False)[0]
    mask = _first_mask(r, w, h)
    if mask is None:
        return None
    if float(mask.mean()) < 0.01:
        return None
    return mask


def _geom(mask: np.ndarray) -> dict:
    ys, xs = np.where(mask)
    return {
        "xs": xs,
        "ys": ys,
        "x1": int(xs.min()),
        "y1": int(ys.min()),
        "x2": int(xs.max()),
        "y2": int(ys.max()),
        "w": int(xs.max() - xs.min()),
        "h": int(ys.max() - ys.min()),
        "area": float(mask.mean()),
    }


def _is_cartish(g: dict, width: int, height: int) -> bool:
    # Large object sitting on the ground — cart body / wheels, not a bag.
    return (g["y2"] / height > 0.82 and g["area"] > 0.10) or (
        g["x1"] / width < 0.05 and g["area"] > 0.10
    )


def _split_if_wide(image_path: str, mask: np.ndarray, width: int, height: int, depth: int = 0) -> list:
    g = _geom(mask)
    wide = g["w"] / width > 0.22 and g["w"] / max(g["h"], 1) > 0.42
    if not wide or depth >= 2:
        return [] if _is_cartish(g, width, height) else [mask]
    mid = float(np.median(g["xs"]))
    left = [g["x1"], g["y1"], mid + 0.08 * g["w"], g["y2"]]
    right = [mid - 0.08 * g["w"], g["y1"], g["x2"], g["y2"]]
    out = []
    for bb in (left, right):
        m2 = _sam_box(image_path, bb, width, height)
        if m2 is None:
            continue
        out.extend(_split_if_wide(image_path, m2, width, height, depth + 1))
    return out


def _cutout_png(image: Image.Image, mask: np.ndarray) -> bytes:
    arr = np.array(image.convert("RGBA"))
    out = np.zeros_like(arr)
    out[mask] = arr[mask]
    ys, xs = np.where(mask)
    pad = 4
    xa, xb = max(0, int(xs.min()) - pad), min(arr.shape[1], int(xs.max()) + pad)
    ya, yb = max(0, int(ys.min()) - pad), min(arr.shape[0], int(ys.max()) + pad)
    crop = Image.fromarray(out[ya:yb, xa:xb])
    buf = io.BytesIO()
    crop.save(buf, format="PNG")
    return buf.getvalue()


_MIN_BOX = 0.01        # smallest box side, fraction of the image
_MAX_POINTS = 32
_MIN_MASK_AREA = 0.001  # recut rejects masks under 0.1% of the image


def _frac(v, name: str) -> float:
    if isinstance(v, bool) or not isinstance(v, (int, float)):
        raise ValueError(f"{name} must be a number")
    v = float(v)
    if not math.isfinite(v) or v < 0.0 or v > 1.0:
        raise ValueError(f"{name} must be within 0..1")
    return v


def parse_prompt(raw) -> dict:
    """Validate a recut prompt (model-agnostic, v1). Coordinates are fractions 0..1.

    {"v":1,"box":[x1,y1,x2,y2]|null,"points":[{"x":f,"y":f,"label":1|0},...]}
    label 1 includes, 0 excludes. A box or at least one include point is required.
    Returns {"box": [x1,y1,x2,y2]|None, "points": [(x, y, label), ...]}.
    """
    if isinstance(raw, (str, bytes, bytearray)):
        try:
            raw = json.loads(raw)
        except ValueError as e:
            raise ValueError("prompt is not valid JSON") from e
    if not isinstance(raw, dict):
        raise ValueError("prompt must be a JSON object")
    v = raw.get("v")
    if isinstance(v, bool) or not isinstance(v, int) or v != 1:
        raise ValueError("unsupported prompt version")
    box = raw.get("box")
    if box is not None:
        if not isinstance(box, (list, tuple)) or len(box) != 4:
            raise ValueError("box must be [x1,y1,x2,y2]")
        box = [_frac(c, "box") for c in box]
        if box[2] - box[0] < _MIN_BOX or box[3] - box[1] < _MIN_BOX:
            raise ValueError("box is too small or inverted")
    pts_in = raw.get("points", [])
    if pts_in is None:
        pts_in = []
    if not isinstance(pts_in, (list, tuple)):
        raise ValueError("points must be a list")
    if len(pts_in) > _MAX_POINTS:
        raise ValueError(f"at most {_MAX_POINTS} points")
    points = []
    for p in pts_in:
        if not isinstance(p, dict):
            raise ValueError("each point must be an object")
        label = p.get("label")
        if isinstance(label, bool) or label not in (0, 1) or not isinstance(label, int):
            raise ValueError("point label must be 1 (include) or 0 (exclude)")
        points.append((_frac(p.get("x"), "point x"), _frac(p.get("y"), "point y"), label))
    if box is None and not any(p[2] == 1 for p in points):
        raise ValueError("need a box or at least one include point")
    return {"box": box, "points": points}


def _sam_prompt(image_path: str, prompt: dict, w: int, h: int) -> np.ndarray | None:
    """The only SAM-specific step of /recut: prompt dict -> bool (h, w) mask or None.

    ultralytics 8.4.124 SAM2Predictor takes a box and points in ONE call: its
    _prepare_prompts (ultralytics/models/sam/predict.py) turns the box into two
    corner points labelled 2 and 3 and prepends them to the point list, so
    `bboxes=` plus `points=`/`labels=` is a joint prompt. For one object the
    points must be shaped (1, k, 2) and labels (1, k), pixels of the original
    image, label 1 foreground / 0 background. The docs page
    https://docs.ultralytics.com/models/sam-2/ documents box and points only
    separately; the joint call rests on the installed source. A later SAM 3
    switch replaces just this function.
    """
    kwargs = {}
    if prompt["box"] is not None:
        x1, y1, x2, y2 = prompt["box"]
        kwargs["bboxes"] = [[x1 * w, y1 * h, x2 * w, y2 * h]]
    if prompt["points"]:
        kwargs["points"] = [[[x * w, y * h] for x, y, _ in prompt["points"]]]
        kwargs["labels"] = [[int(lab) for _, _, lab in prompt["points"]]]
    r = _models["sam"].predict(image_path, verbose=False, **kwargs)[0]
    return _first_mask(r, w, h)


def recut(image_path: str, prompt) -> dict:
    """Human-prompted single cutout: {bbox: [x1,y1,x2,y2] fractions, png: bytes, model: str}.

    Loads SAM only. Never runs _split_if_wide or _is_cartish: the human decides
    what the object is. The mask is kept exactly as SAM returns it.
    """
    prompt = parse_prompt(prompt)
    with _lock:
        _sam_loaded()
        image = Image.open(image_path).convert("RGB")
        width, height = image.size
        mask = _sam_prompt(image_path, prompt, width, height)
        if mask is None or float(mask.mean()) < _MIN_MASK_AREA:
            raise EmptyMask("no usable mask for this prompt")
        g = _geom(mask)
        bbox = [
            round(g["x1"] / width, 4),
            round(g["y1"] / height, 4),
            round(g["x2"] / width, 4),
            round(g["y2"] / height, 4),
        ]
        return {"bbox": bbox, "png": _cutout_png(image, mask), "model": "sam2_t"}


def segment_products(image_path: str, classes: str | None = None) -> list[dict]:
    """Return [{bbox: [x1,y1,x2,y2] fractions, png: bytes}, ...]."""
    with _lock:
        _models_loaded(_class_list(classes))
        image = Image.open(image_path).convert("RGB")
        width, height = image.size
        det = _models["yolo"].predict(image_path, conf=0.08, verbose=False)[0]
        if det.boxes is None or len(det.boxes) == 0:
            return []

        regions: list[np.ndarray] = []
        for b in det.boxes:
            bb = [float(x) for x in b.xyxy[0].tolist()]
            mask = _sam_box(image_path, bb, width, height)
            if mask is None:
                continue
            regions.extend(_split_if_wide(image_path, mask, width, height))

        out = []
        for mask in regions:
            g = _geom(mask)
            bbox = [
                round(g["x1"] / width, 4),
                round(g["y1"] / height, 4),
                round(g["x2"] / width, 4),
                round(g["y2"] / height, 4),
            ]
            out.append({"bbox": bbox, "png": _cutout_png(image, mask)})
        return out
