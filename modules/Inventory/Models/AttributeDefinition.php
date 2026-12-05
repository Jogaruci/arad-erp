<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use App\Core\Database\Concerns\HasOptimisticLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttributeDefinition extends Model
{
    use HasOptimisticLock;

    protected $table = 'inv_attribute_definitions';

    protected $guarded = ['id', 'created_at', 'updated_at', 'version'];

    protected $casts = [
        'show_unit_in_name' => 'boolean',
        'is_active' => 'boolean',
        'validation' => 'array',
        'version' => 'integer',
    ];

    public function options(): HasMany
    {
        return $this->hasMany(AttributeOption::class, 'attribute_id')->orderBy('sort');
    }
}
