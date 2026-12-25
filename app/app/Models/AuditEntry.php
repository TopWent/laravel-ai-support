<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

#[Table('audit_log')]
#[Unguarded]
class AuditEntry extends Model
{
    public const UPDATED_AT = null;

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
