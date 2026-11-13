<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A previous password hash of an account (never the plain password). Written by User when its password changes.
 */
class PasswordHistory extends Model
{
    const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'password',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
    ];
}
