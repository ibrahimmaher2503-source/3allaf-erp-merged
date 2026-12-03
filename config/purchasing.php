<?php

declare(strict_types=1);

/*
 * Owner decision 2026-12-02: purchase orders are retired. Purchase invoices are the only purchasing
 * document and post on save. Existing order records stay in the database and remain printable by URL;
 * creating, editing, approving or cancelling orders is denied and the order pages redirect to invoices.
 * Set PURCHASE_ORDERS_ENABLED=true to bring the order screens back without a code change.
 */
return [
    'purchase_orders_enabled' => (bool) env('PURCHASE_ORDERS_ENABLED', false),
];
