<?php

return [
    // Enable only after the Bigu account binding and provider setup are ready.
    'enabled' => (bool) env('BIGU_INTEGRATION_ENABLED', false),
];
