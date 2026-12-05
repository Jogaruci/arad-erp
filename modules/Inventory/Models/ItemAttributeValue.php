<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Value of a technical attribute. value_text = as typed ("10k"),
 * value_num = SI base value (10000). Primary key: (item_id, attribute_id).
 */
class ItemAttributeValue extends Model
{
    protected $table = 'inv_item_attribute_values';

    public $incrementing = false;

    protected $primaryKey = null;

    const CREATED_AT = null;

    protected $guarded = [];

    protected $casts = ['value_bool' => 'boolean', 'value_date' => 'date'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function definition(): BelongsTo
    {
        return $this->belongsTo(AttributeDefinition::class, 'attribute_id');
    }
}
