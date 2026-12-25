<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\RouteKey;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[RouteKey('slug')]
#[Unguarded]
class Article extends Model
{
    protected $casts = ['published' => 'boolean'];

    /** @return HasOne<ArticleIngestion, $this> */
    public function ingestion(): HasOne
    {
        return $this->hasOne(ArticleIngestion::class);
    }
}
