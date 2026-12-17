<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SessionParticipant extends Model
{
    /** Seconds without a ping before a participant counts as offline. */
    public const ONLINE_SECONDS = 30;

    /** Characters drawn by resources/js/components/LobbyAvatar.vue. */
    public const AVATARS = ['sprout', 'bolt', 'cub', 'bot', 'ghost', 'owl', 'cat', 'frog'];

    protected $fillable = [
        'assessment_session_id', 'student_id', 'joined_at', 'last_seen_at',
        'nickname', 'avatar', 'locked_at', 'forgiven_violations',
    ];

    protected $casts = [
        'joined_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'locked_at' => 'datetime',
        'forgiven_violations' => 'integer',
    ];

    public function session()
    {
        return $this->belongsTo(AssessmentSession::class, 'assessment_session_id');
    }

    public function messages()
    {
        return $this->hasMany(SessionMessage::class);
    }

    /** What classmates see: never the student's real name. */
    public function card(): array
    {
        return [
            'nickname' => $this->nickname ?? 'Player '.$this->id,
            'avatar' => $this->avatar ?? self::AVATARS[$this->id % count(self::AVATARS)],
        ];
    }

    /** Stable and safe to show classmates: it names no student and opens nothing. */
    public function publicKey(): string
    {
        return substr(hash_hmac('sha256', "participant:{$this->id}", (string) config('app.key')), 0, 16);
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function isOnline(): bool
    {
        return $this->last_seen_at->greaterThan(now()->subSeconds(self::ONLINE_SECONDS));
    }
}
