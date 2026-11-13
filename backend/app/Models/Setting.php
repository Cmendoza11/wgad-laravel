<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One administrator-editable setting. Read and write them through App\Support\Settings, which knows the keys,
 * their defaults and validation rules.
 */
class Setting extends Model
{
    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'key',
        'value',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'json',
        ];
    }
}
