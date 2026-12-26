<?php

namespace Wazza\SyncModelToCrm\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Wazza\SyncModelToCrm\Http\Controllers\CrmProviders\HubSpotController;
use Wazza\SyncModelToCrm\Traits\HasCrmSync;

class User extends Model
{
    use HasCrmSync, SoftDeletes;

    protected $table = 'users';
    protected $guarded = [];

    public $syncModelCrmEnvironment = 'sandbox';
    public $syncModelCrmPropertyMapping = ['hubspot' => ['name' => 'firstname', 'email' => 'email']];
    public $syncModelCrmUniqueSearch = ['hubspot' => ['email' => 'email']];
    public $syncModelCrmRelatedObject = 'contact';
    public $syncModelCrmDeleteRules = [
        'hard_delete' => ['hubspot' => true],
        'soft_delete' => ['hubspot' => ['hs_lead_status' => 'DELETED']],
    ];
    public $syncModelCrmActiveRules = ['hubspot' => ['hs_lead_status' => 'OPEN']];
    public $syncModelCrmAssociateRules = [
        [
            'assocMethod' => 'entity',
            'provider' => ['hubspot' => [[
                'association_category' => HubSpotController::ASSOCIATION_CATEGORY__HUBSPOT_DEFINED,
                'association_type_id' => HubSpotController::ASSOCIATION_TYPE_ID__CONTACT_TO_COMPANY,
            ]]],
        ],
    ];

    public function entity()
    {
        return $this->belongsTo(Entity::class);
    }

    public function reseller()
    {
        return $this->belongsTo(Entity::class);
    }
}
