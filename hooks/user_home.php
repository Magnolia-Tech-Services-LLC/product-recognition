<?php

include_once __DIR__ . '/all.php';

/**
 * Add Product suggestions link to the User menu so taggers without Team Centre access can reach it (#66).
 */
function HookProduct_recognitionUser_homeUser_home_additional_links(): bool
{
    return pr_render_review_menu_link();
}
