<?php

declare(strict_types=1);

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;

class AttributeOption extends Model
{
    protected $table = 'inv_attribute_options';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['is_active' => 'boolean'];
}
