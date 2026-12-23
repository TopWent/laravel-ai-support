<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ArticleIngestion extends Model
{
    public $timestamps = false;

    protected $primaryKey = 'article_id';

    public $incrementing = false;

    public function isCurrent(): bool
    {
        return $this->indexed_version === $this->version;
    }
}
