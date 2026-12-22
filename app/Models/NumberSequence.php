<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The next number in a workspace's estimate or invoice series. Only moves forward. */
class NumberSequence extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['next_value' => 'integer'];
    }
}
