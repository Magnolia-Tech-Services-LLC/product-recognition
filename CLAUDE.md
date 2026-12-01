# CLAUDE.md

Guidance for coding agents working in `product-recognition`.

## Overview

`product_recognition` is a ResourceSpace plugin (`config/`, `dbstruct/`, `hooks/`, `include/`, `languages/`, `pages/`, `scripts/*.php`) paired with a companion FastAPI DINOv2 service (`scripts/dinov2_service.py`, `scripts/segment_products.py`, `scripts/bag_features.py`, `scripts/Dockerfile`).

- Identifies products from image pixels by DINOv2 nearest-neighbour retrieval against `product_reference` (`modelkeyword` / Name field).
- Localises product cutouts on lifestyle frames via `POST /segment` (YOLO-World + SAM2) and studio edge trimming (`include/product_recognition_view.php`).
- Matches individual bags across cutouts via `POST /cutout_features` and `POST /match_bags` (`include/product_recognition_bag_gates.php`, `include/product_recognition_bag_match.php`).

## Commands

Test image: php:8.3-cli@sha256:a59cecda6bd7ba9b117d3f1047963fdd6e04f8a87012401831ef3caf44324f9a

The container image above provides PHP 8.3 CLI and `bash` (no GD, Python, database, DINOv2 service, ResourceSpace tree, or external `product-category-map.php`):

- Test: `set -euo pipefail; while IFS= read -r -d '' f; do php -l "$f" || exit 1; done < <(find . -type f -name '*.php' -print0 | sort -z); for f in scripts/product_recognition_selfcheck_*.php; do [ -f "$f" ] || exit 1; case "$f" in *_identity.php|*_colorway.php) continue ;; esac; echo "== $f =="; php "$f" || exit 1; done`
- Build: none

`Test` lints every `.php` file and runs all standalone selfcheck scripts in `scripts/` that need no live database, service, or ResourceSpace boot (`_backfill`, `_bag_match`, `_human_edit`, `_regions_backfill`, `_regions_read`, `_sheet_catalog`, `_studio_trim`, `_unique_keys`). `_identity.php` and `_colorway.php` are include-only fragments loaded by `product_recognition_selfcheck.php` and cannot run on their own. Any new `scripts/product_recognition_selfcheck_*.php` file is picked up automatically by `Test` and must be runnable standalone without a database, service, or ResourceSpace install (guard `pr_check()` with `if (!function_exists('pr_check'))`, and skip GD-only assertions cleanly when `imagecreatetruecolor` is unavailable).

### Other checks (not run in `Test image`)

- Python companion-service tests (no database or model weights needed; `test_bag_features.py` requires `numpy` and `Pillow`, while the endpoint tests import `dinov2_service.py` so they also need `torch`, `fastapi`, `uvicorn`, `mysql-connector-python`, `python-multipart`, and `httpx`, exiting 0 with `skipped:` only when their guarded top-level imports are missing):
  ```bash
  python3 scripts/test_bag_features.py
  python3 scripts/test_bag_endpoints.py
  python3 scripts/test_identify_neighbors_only.py
  ```
- Sheet/path fixture check (no ResourceSpace boot or database, but requires external `product-category-map.php`):
  ```bash
  php scripts/product_recognition_sheet_check.php
  ```
- Live container checks (require a running ResourceSpace + MySQL stack and companion service):
  ```bash
  php /var/www/html/plugins/product_recognition/scripts/product_recognition_selfcheck.php
  python /app/product_recognition_check.py
  ```

## Deploy path

**Merging to `main` deploys nothing.** This repository has no CI/CD workflow or automatic deploy hook.

- **ResourceSpace plugin:** This repo's contents mount or copy into `/var/www/html/plugins/product_recognition/` in the target ResourceSpace installation (`product_recognition.yaml`, `install.txt`) and are activated in ResourceSpace (`Admin -> System -> Plugins`).
- **Companion service:** Built from `scripts/Dockerfile` (`scripts/README.md`) and run on port `8001` (`CMD ["python", "dinov2_service.py", "--port", "8001"]`, liveness `GET /health`). Default plugin URL: `$product_recognition_service_url = "http://product-recognition:8001"` (`config/config.php`).
- **Nightly batch:** Runs `php /var/www/html/plugins/product_recognition/scripts/product_recognition_cli.php --all` from `product-recognition.timer`, not `cron.php` (`hooks/all.php`).

## Architecture notes

- **External identity grammar:** `include/product_recognition_identity.php` loads `product-category-map.php` at runtime from `/opt/rs-defaults/product-category-map.php` or an ancestor `resourcespace-product-identity/product-category-map.php` / `product-category-map.php`. Never ship a copy of `product-category-map.php` in this repo (`scripts/product_recognition_selfcheck.php` asserts its absence).
- **Unique indexes (`dbstruct/`):** ResourceSpace's `check_db_structs` ignores `Non_unique = 0` in `dbstruct/index_*.txt` and creates plain non-unique indexes. Any table using `ON DUPLICATE KEY UPDATE` on a non-primary index must enforce uniqueness at runtime via `pr_ensure_unique_key()`, and every unique index declared in `dbstruct/index_*.txt` must be covered by `pr_ensure_unique_key()` or `CREATE TABLE IF NOT EXISTS ... UNIQUE KEY` (checked by `scripts/product_recognition_selfcheck_unique_keys.php`).
- **Lazy CLI tables:** `product_bag_tag`, `product_cutout_feature`, `product_bag_match`, `product_sheet_row`, and `product_sheet_state` are created with `CREATE TABLE IF NOT EXISTS` by CLI writing modes, never during web requests (`install.txt`, `include/product_recognition_bag_gates.php`, `include/product_recognition_sheet.php`).
