<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Student extends Model
{
    protected $fillable = ['user_id', 'student_no', 'first_name', 'last_name', 'email', 'course', 'year_level'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function enrollments()
    {
        return $this->hasMany(Enrollment::class);
    }

    public function sections()
    {
        return $this->hasManyThrough(Section::class, Enrollment::class, 'student_id', 'id', 'id', 'section_id');
    }

    public function submissions()
    {
        return $this->hasMany(Submission::class);
    }

    public function grades()
    {
        return $this->hasMany(Grade::class);
    }

    /**
     * The account's roster record: the linked one, or else an unlinked
     * record created for a student account's email. Matching on email alone
     * needs proof that the address is theirs.
     */
    public static function forUser(User $user): ?self
    {
        if ($user->student || ! $user->isStudent() || $user->email_verified_at === null) {
            return $user->student;
        }

        return static::query()->whereNull('user_id')->where('email', $user->email)->first();
    }

    /**
     * Link this record to the account and copy the account's name and
     * email onto it (the email only if no other record already uses it).
     */
    public function linkToUser(User $user): void
    {
        $attributes = ['user_id' => $user->id];

        foreach (['first_name', 'last_name'] as $field) {
            if (filled($user->{$field})) {
                $attributes[$field] = $user->{$field};
            }
        }

        if (! static::query()->where('email', $user->email)->whereKeyNot($this->id)->exists()) {
            $attributes['email'] = $user->email;
        }

        $this->forceFill($attributes)->save();
    }

    public function getFullNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }
}
