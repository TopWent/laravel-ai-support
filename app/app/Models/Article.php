<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Article extends Model
{
    protected $guarded = [];

    protected $casts = ['published' => 'boolean'];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /** @return HasOne<ArticleIngestion, $this> */
    public function ingestion(): HasOne
    {
        return $this->hasOne(ArticleIngestion::class);
    }
}
