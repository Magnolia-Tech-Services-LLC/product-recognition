<?php

include_once __DIR__ . '/all.php';

/**
 * Add Product suggestions link to Team Centre for users with product_recognition_accept (#66).
 */
function HookProduct_recognitionTeam_homeCustomteamfunction(): bool
{
    return pr_render_review_menu_link();
}
