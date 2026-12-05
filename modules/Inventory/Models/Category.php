<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use App\Core\Database\Concerns\HasOptimisticLock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Category tree of any depth. "path" (ltree) and "depth" are maintained by
 * the database; never set them from PHP.
 */
class Category extends Model
{
    use HasOptimisticLock;
    use SoftDeletes;

    protected $table = 'inv_categories';

    protected $guarded = ['id', 'uuid', 'path', 'depth', 'created_at', 'updated_at', 'deleted_at', 'version'];

    protected $casts = ['is_active' => 'boolean', 'depth' => 'integer', 'version' => 'integer'];

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort')->orderBy('name');
    }

    /** This category and all its subcategories (any depth). */
    public function scopeSubtreeOf(Builder $query, self $category): Builder
    {
        return $query->whereRaw('path <@ ?::ltree', [$category->path]);
    }

    /** This category and its ancestors, root first (for inherited attributes and templates). */
    public function scopeAncestorsOf(Builder $query, self $category): Builder
    {
        return $query->whereRaw('path @> ?::ltree', [$category->path])->orderBy('depth');
    }

    /** Name template of this category or the nearest ancestor that has one. */
    public function effectiveNameTemplate(): ?string
    {
        return static::query()->ancestorsOf($this)
            ->whereNotNull('name_template')
            ->reorder('depth', 'desc')
            ->value('name_template');
    }
}
