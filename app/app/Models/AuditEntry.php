<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditEntry extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'audit_log';

    protected $guarded = [];

    protected $casts = ['data' => 'array'];

    public static function record(?User $actor, string $action, Model $subject, array $data = []): void
    {
        self::create([
            'user_id' => $actor?->id,
            'action' => $action,
            'subject' => strtolower(class_basename($subject)).':'.$subject->getKey(),
            'data' => $data,
        ]);
    }
}
