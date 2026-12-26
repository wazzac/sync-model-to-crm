<?php

namespace Wazza\SyncModelToCrm\Tests\Fixtures;

use Wazza\SyncModelToCrm\Traits\ShouldSyncToCrmOnDelete;
use Wazza\SyncModelToCrm\Traits\ShouldSyncToCrmOnSave;

class AutoSyncUser extends User
{
    use ShouldSyncToCrmOnSave, ShouldSyncToCrmOnDelete;
}
