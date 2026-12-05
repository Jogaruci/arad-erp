<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use App\Core\Database\Concerns\HasOptimisticLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Level 1 of the inventory: Components, Finished Products, Assets ... */
class Section extends Model
{
    use HasOptimisticLock;
    use SoftDeletes;

    protected $table = 'inv_sections';

    protected $guarded = ['id', 'uuid', 'created_at', 'updated_at', 'deleted_at', 'version'];

    protected $casts = ['is_active' => 'boolean', 'version' => 'integer'];

    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }
}
