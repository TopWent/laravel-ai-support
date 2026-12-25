<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table(key: 'article_id', incrementing: false, timestamps: false)]
class ArticleIngestion extends Model
{
    public function isCurrent(): bool
    {
        return $this->indexed_version === $this->version;
    }
}
