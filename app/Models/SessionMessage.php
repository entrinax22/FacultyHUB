<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A warning shown on one student's screen. */
class SessionMessage extends Model
{
    protected $fillable = ['session_participant_id', 'body', 'read_at'];

    protected $casts = ['read_at' => 'datetime'];
}
