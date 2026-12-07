<?php

return [
    // Stop new generation without deleting inventory, templates or applied receipts.
    'generation_enabled' => env('RESIDENTIAL_GENERATION_ENABLED', true),
];
