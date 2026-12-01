# DINOv2 product-recognition service

Answers "which product does this image show" by nearest-neighbour retrieval against a
reference set derived from an existing product (category-tree) field. Owns `/vector`
(image-only, dinov2 space), `/identify`, `/calibrate`, `/health`, and `/segment`
(lifestyle instances), plus `/cutout_features` and `/match_bags` (tag one bag, find the same bag).

The ResourceSpace plugin lives alongside this service in `plugins/product_recognition/`.
Point the plugin setup page at this URL. The plugin does not create the product field.

## Why DINOv2 and not CLIP

76.5% precision@10 against CLIP's 57.5% on one matched 2,903-resource pool. CLIP
separates categories; DINOv2 separates instances, which is the actual question here.

## Deploying alongside a ResourceSpace stack

The service reads the RS database directly (`resource_dinov2_vector`,
`product_reference`) and needs no filestore access for `/identify` — the plugin sends a
resource ref and the vector is read from the DB.

`POST /segment` localises product instances on a lifestyle frame (YOLO-World cluster,
SAM2 refine, split a wide mask). Class names come from the request `classes` field, or
`SEGMENT_CLASSES` (comma-separated, default `product`). The plugin sends the preview JPEG
and stores each region's bbox plus the returned PNG cutout. Ultralytics and CLIP are
imported on first `/segment`; `/identify` still starts without them. A missing CLIP
package returns 503 and is not retried in-process (no git AutoUpdate on every request).

`POST /recut` (multipart `image` + form `prompt`) cuts one object from a human prompt:
`{"v":1,"box":[x1,y1,x2,y2]|null,"points":[{"x":f,"y":f,"label":1|0}]}`, fractions 0..1
(label 1 include, 0 exclude; a box or one include point is required). It loads SAM2 only
(no YOLO-World or CLIP), never splits or cart-filters, and returns
`{bbox, png_base64, model}`. 422 for a bad prompt or an empty mask, 503 when SAM is
unavailable. Tests: `python3 scripts/test_recut.py`.

```yaml
  product-recognition:
    build: ./product-recognition/service     # or a prebuilt image
    restart: unless-stopped
    depends_on:
      mysql:
        condition: service_healthy
    environment:
      CLIP_DB_USER: ${MYSQL_USER}
      CLIP_DB_PASS: ${MYSQL_PASSWORD}
      CLIP_DB_HOST: mysql
      YOLO_WEIGHTS: /app/weights/yolov8s-worldv2.pt
      SAM_WEIGHTS: /app/weights/sam2_t.pt
      SEGMENT_CLASSES: product
    volumes:
      - dinov2_cache:/root/.cache          # torch.hub pulls ViT-B/14 at runtime
    expose:
      - "8001"
    healthcheck:
      # /health is async liveness (no DINOv2) so the probe never waits on the
      # inference threadpool. Do not probe /docs (urlopen with no timeout leaks CLOSE_WAIT FDs).
      test: ["CMD", "python", "-c", "import urllib.request; urllib.request.urlopen('http://localhost:8001/health', timeout=2)"]
      interval: 30s
      timeout: 10s
      retries: 5
      start_period: 60s
    mem_limit: 6g                           # SEE BELOW — YOLO+SAM on CPU on top of DINOv2
    cpus: 8                                 # persist the cap; docker update --cpus=8 is lost on recreate
```

YOLO, SAM, and CLIP ViT-B/32 are baked at `/app/weights` (ultralytics' default
WEIGHTS_DIR). First `/segment` after `--force-recreate` must not hit GitHub or
Azure. Cap the service at 8 CPUs (`cpus: 8` in compose). `docker update --cpus=8`
is lost on recreate. Start only this service (not `clip`) with:

```
docker compose --profile ai up -d --build product-recognition
```

Then point the plugin at it: `$product_recognition_service_url = "http://product-recognition:8001"`.

`PRODUCT_RECOGNITION_API_KEY` enables a shared-secret check; leave unset when the
service has no published host port and is reachable only from the stack's own network.

## Memory limit is an estimate, not a measurement

The 3 GiB limit on the combined CLIP+DINOv2 container was measured; **this split has
not been**, and `/segment` now also loads YOLO-World + SAM2-tiny on CPU.

| | |
|---|---|
| DINOv2 resident overhead, measured on top of the CLIP baseline | 0.28 GiB |
| torch runtime baseline this process now carries alone (was shared with CLIP) | ~0.9 GiB |
| reference matrix at the full library, 115,584 × 768 × 4 | 339 MiB |
| rebuild transiently holds old and new matrices | +339 MiB |
| YOLO-World v2s + SAM2-tiny weights and ultralytics runtime (CPU, unmeasured) | ~2–3 GiB |
| **estimated total with /segment loaded** | **~5 GiB** |

6g is that plus margin. `/identify` still scores with a numpy matmul (no FAISS copy).
Do not start a CLIP semantic-search container at the same moment unless the host has
headroom. **Measure RSS after the first /segment rather than after the first OOM.**

`/segment` and DINOv2 (`/vector`, and `/identify` with an image) share one
`threading.Lock` so they cannot overlap. `/identify` by resource-ref and
`/calibrate` are numpy and stay unlocked. `/health` is async and never takes
the lock. Drop the lock only after measured `memory.peak` on a sequential
`/segment` is under ~4.0 GiB with ≥1.5 GiB headroom.

## Tag one bag, find the same bag (#34)

`POST /cutout_features` takes a cutout PNG and returns `{status, dinov2, hist}`: a 768-float
DINOv2 vector and a 1152-float sqrt Lab histogram (8 x 12 x 12), little-endian float32 in
base64. `status: "unusable"` means fewer than 1500 opaque pixels, or not an image.
The arithmetic is `bag_features.py`, a line-for-line copy of the measured reference
(longest side 448, alpha > 128, square white pad, 224). It is deliberately not the Resize 256 +
CenterCrop path `/vector` uses. Change it and the 0.85 / 0.90 cutoffs stop meaning what they
were measured as.

`POST /match_bags` takes ids, not vectors: `{db, queries, candidates, mix?, near_copy?}`. It
reads `product_cutout_feature` itself and returns raw scores per key (colorway pool, product
|colorway pool on the same shoot), each with the best score over everything and over seeds
only. Gates, margins and what may be written are PHP's (`product_recognition_bag_gates.php`).
`near_copy` and the `hide_*` query fields exist for `--bag-match-report` only.

The three tables (`product_bag_tag`, `product_cutout_feature`, `product_bag_match`) are created
by the plugin's CLI writing modes with `CREATE TABLE IF NOT EXISTS` statements that match
`dbstruct/`, as the sheet tables are. A web request or a read-only mode never creates them and
never runs ResourceSpace's structure check. The service reads a cutout's features by index, so
the plugin sends only cutouts whose stored file checksum and box still match the photo (IoU >= 0.9).

`--seed-bag-tags-from-metadata [--per-pair=N] [--dry-run]` seeds bags from photos whose Name and Colorway
tags are unambiguous (one of each, one current cutout), at most N per Name+Colorway pair (default 10), studio
shots first. Rows go through the `--import-bag-tags` path with `user = -1`; `--unseed-metadata-bag-tags`
deletes exactly those rows. A person's seeds have `user > 0` and are never touched.

Tests, no model and no database needed (numpy and Pillow; the endpoint test also needs torch,
fastapi and httpx, and skips without them):

```
python3 scripts/test_bag_features.py
python3 scripts/test_bag_endpoints.py
php scripts/product_recognition_selfcheck_bag_match.php
```
