<?php

/**
 * Loads the module's classes: the shared core (lib/) and the WebEngine side (src/).
 *
 * @license MIT
 */

foreach (['Signature', 'Money', 'Api', 'Checkout', 'Events', 'Notes'] as $cripayFile) {
    require_once __DIR__ . '/lib/' . $cripayFile . '.php';
}
foreach (['Store', 'Config', 'Purchase', 'Webhook'] as $cripayFile) {
    require_once __DIR__ . '/src/' . $cripayFile . '.php';
}
