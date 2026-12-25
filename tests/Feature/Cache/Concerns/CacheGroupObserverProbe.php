<?php

namespace Tests\Feature\Cache\Concerns;

use Illuminate\Database\Eloquent\Model;

class CacheGroupObserverProbe extends Model
{
    protected $table = 'tags';

    protected $fillable = ['tag', 'visit_count'];
}
