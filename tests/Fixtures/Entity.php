<?php

namespace Wazza\SyncModelToCrm\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Wazza\SyncModelToCrm\Traits\HasCrmSync;

class Entity extends Model
{
    use HasCrmSync;

    protected $table = 'entities';
    protected $guarded = [];

    public $syncModelCrmPropertyMapping = ['hubspot' => ['name' => 'name', 'website' => 'domain']];
    public $syncModelCrmUniqueSearch = ['hubspot' => ['website' => 'domain']];
    public $syncModelCrmRelatedObject = 'company';
}
