<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * The link between a Product and a Supplier, with the facts that belong to the pairing
 * itself. Using a Pivot model (instead of a bare table) gives these columns proper casts.
 */
class ProductSupplier extends Pivot
{
    protected $table = 'product_supplier';

    public $incrementing = false;

    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'lead_time_days' => 'integer',
            'is_preferred' => 'boolean',
        ];
    }
}
