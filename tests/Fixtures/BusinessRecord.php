<?php

namespace Midariadev\Multitenant\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Midariadev\Multitenant\Concerns\BelongsToBusiness;

class BusinessRecord extends Model
{
    use BelongsToBusiness;

    public $timestamps = false;
}
