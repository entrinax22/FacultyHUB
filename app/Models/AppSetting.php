<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Site-wide switches, kept in a single row. Until an admin saves one, the
 * defaults below apply.
 */
class AppSetting extends Model
{
    protected $fillable = [
        'require_student_email_verification',
        'require_password_change_code',
    ];

    protected $attributes = [
        'require_student_email_verification' => true,
        'require_password_change_code' => true,
    ];

    protected $casts = [
        'require_student_email_verification' => 'boolean',
        'require_password_change_code' => 'boolean',
    ];

    public static function current(): self
    {
        return static::query()->first() ?? new static;
    }
}
