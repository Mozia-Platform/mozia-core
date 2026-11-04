<?php

namespace App\Events;

use Modules\Apps\app\Models\App;

class AppCreated extends MoziaEvent
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }
}
