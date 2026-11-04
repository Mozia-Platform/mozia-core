<?php

namespace App\Events;

use Modules\Apps\app\Models\App;
use Modules\Files\app\Models\File;

class FileUploaded extends MoziaEvent
{
    public function __construct(
        App $app,
        public File $file,
    ) {
        parent::__construct($app);
    }
}
