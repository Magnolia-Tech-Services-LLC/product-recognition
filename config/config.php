<?php

# Companion FastAPI process (plugins/product_recognition/scripts/). Override per install
# on the plugin setup page or here. Docker Compose service name is a convention, not a
# requirement.
$product_recognition_service_url = "http://product-recognition:8001";
$product_recognition_api_key = "";
$product_recognition_space = "dinov2";

# Recognition bind. The setup page does not set this. pr_product_field() uses
# modelkeyword (Name) once leftover Model-tree and Family product_reference rows
# are gone. Until then it follows those rows. --migrate-family remaps them.
# Products come from the Master Product List, not from this value.
# The refresh reads that sheet using the PR_GOOGLE_SA_JSON environment variable
# (raw Google service-account JSON text, supplied by the deploy platform - never a
# file on disk). When unset, the refresh is skipped.
# 0 = not configured. Writes never overwrite a value the field already has.
$product_recognition_field = 0;

# Optional second field shown on the resource view next to the product (color, variant).
# Any fixed-list type (category tree, dynamic keywords, checkbox, dropdown, radio).
# 0 = unused.
$product_recognition_colorway_field = 0;

# Optional Collaboration / Partner field (fixed list). 0 = discover by field name
# "collaboration" when present.
$product_recognition_collab_field = 0;

# Resource types to embed and classify. 1 = Photo in a default RS install.
$product_recognition_resource_types = array(1, 3);

# Nearest neighbours per vote.
$product_recognition_k = 10;

# A neighbour this dissimilar means "nothing in the reference set looks like this".
$product_recognition_min_similarity = 0.5;

# Auto-apply target precision. A product needs ceil(1/(1-target)) references before the
# target is observable, so 0.95 implies 20 and 0.99 implies 100.
$product_recognition_target_precision = 0.95;

# Resources embedded per cron run. The position is stored in sysvars so a killed run
# resumes rather than restarting.
$product_recognition_batch = 5900;

# Photos to scan for products per nightly run (#25): studio trim for Ecomm/Studio, /segment for
# lifestyle. 0 = off. Turning it on is an operator decision: /segment takes about 10 s per
# lifestyle photo here and shares the torch lock with the DINOv2 embedder, so 2000 is hours.
# Resumes from a saved position, like the embed batch. Manual: --regions-backfill [--limit=N].
$product_recognition_regions_nightly = 0;

# Suggestions to raise per cron run.
$product_recognition_classify_batch = 2000;

# Crops of multi-bag photos sent to the vector service per cron run (own budget, on top of
# the resource limit above).
$product_recognition_classify_regions_batch = 300;

# With this false the pipeline still embeds, calibrates and suggests; nothing is written
# to a resource without a person clicking accept.
$product_recognition_auto_apply = false;

# Size/trim variants the pixels cannot see. Missing names are a no-op.
# Grow this list; never shorten it. Runtime also unions pr_never_auto_apply_default().
$product_recognition_never_auto_apply = "Loma XL, Big Rig S-Class, Ryder 14, Loma Lite, El Camino Superlite, Ryder Lefty, Storm Ryder, Loma S-Class, Loma XL S-Class, El Camino S-Class, Ryder S-Class, Ryder 14 S-Class";

# Comma-separated YOLO-World class names for POST /segment (lifestyle localisation).
# Sent with each /segment request; the service also reads SEGMENT_CLASSES as a default.
$product_recognition_segment_classes = "product";

# Optional substring match against the title field to find a PDF product sheet for
# --catalog. Empty disables discovery (catalog ingest is then --resource=N only).
$product_recognition_catalog_title_match = "";

# Tag one bag, find the same bag (#34). A person sets Product and Colorway on one cutout; the
# nightly pass finds the same bag on other cutouts and suggests it on the review page. Nothing
# is written to a photo until a person presses Accept. The cutoffs below mark a suggestion as
# passing the strict gate (shown on the review page, and measured by `product_recognition_cli.php
# --bag-match-report`).
#
# Colorway only: compared within the photo's products. Similarity and margin are measured on
# the 0.5 DINOv2 + 0.5 Lab-histogram score.
$product_recognition_bag_colorway_min_similarity = 0.85;
$product_recognition_bag_colorway_min_margin = 0.10;
# Product + colorway: same shoot only.
$product_recognition_bag_product_min_similarity = 0.90;
$product_recognition_bag_product_min_margin = 0.10;
# Anything at or above this that does not pass goes to the review page as an open match.
$product_recognition_bag_review_floor = 0.75;
# Same shoot = identical Folder Path node set. Folder names (comma-separated) to leave out of
# that set, for copies of a shoot. Re-measure with --bag-match-report before filling this in.
$product_recognition_bag_copy_segments = "";
# Folder Path field.
$product_recognition_bag_shoot_field = 200;
# Cutouts whose features are computed per nightly pass.
$product_recognition_bag_batch = 2000;
# --bag-match-report passes the enable condition only with at least this many held-out
# hidden-colorway queries that had a margin to test (ones with no margin are counted apart).
$product_recognition_bag_report_min_hidden = 50;
# Automatic writing (#37). OFF. When true, the nightly pass writes the strict-gate matches itself
# (only adds, never replaces; never a never-auto-apply product; no identity fields), and only on a
# night when `--bag-match-report` on the reviewed bags passes (it is run first; a failing or stopped
# report means nothing is written). Each write is in the resource log with its run id; take a run
# back with `product_recognition_cli.php --undo-bag-matches --run=ID`. Tags written this way are
# never used as seeds. Turn on only with Danny's approval.
$product_recognition_bag_auto_apply = false;
