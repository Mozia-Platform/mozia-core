<?php

namespace App\Events;

use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;

class AppUserRegistered extends MoziaEvent
{
    public function __construct(
        App $app,
        public AppUser $appUser,
    ) {
        parent::__construct($app);
    }
}
