<?php

return [
    'require_explicit_establishment' => (bool) env('POS_REQUIRE_EXPLICIT_ESTABLISHMENT', false),
    'catalogo_images_dir' => env('CATALOGO_IMAGES_DIR', ''),
    'propina_porcentaje_default' => (float) env('POS_PROPINA_PORCENTAJE', 10.0),
    'propina_auto_mesa' => (bool) env('POS_PROPINA_AUTO_MESA', true),
    'empty_draft_cleanup_hours' => (int) env('POS_EMPTY_DRAFT_CLEANUP_HOURS', 24),
];
