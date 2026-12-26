<?php

namespace Wazza\SyncModelToCrm\Http\Controllers;

use Wazza\SyncModelToCrm\Http\Controllers\Logger\LogController;

class BaseController
{
    /**
     * The logger instance
     *
     * @var LogController
     */
    public $logger;

    /**
     * Create a new controller instance.
     *
     * @param string|null $logIdentifier
     */
    public function __construct(?string $logIdentifier = null)
    {
        // set the logger instance
        $this->logger = new LogController($logIdentifier);
    }
}
