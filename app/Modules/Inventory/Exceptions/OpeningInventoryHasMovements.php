<?php

declare(strict_types=1);

namespace App\Modules\Inventory\Exceptions;

use InvalidArgumentException;

final class OpeningInventoryHasMovements extends InvalidArgumentException
{
    public function __construct(public readonly int $productId)
    {
        parent::__construct(__('Opening inventory is blocked because this product and location already have inventory movements.'));
    }
}