<?php

declare(strict_types=1);

/*
 * Owner decision 2026-12-02 / 2026-12-04: operational approvals and the approval inbox are retired
 * across the system. Operations execute directly under their creation/submission permissions while
 * preserving audit logs, posting rules, and historical approval_records rows.
 * Set APPROVALS_ENABLED=true to restore the approval inbox screens without a code change.
 */
return [
    'enabled' => (bool) env('APPROVALS_ENABLED', false),
];
