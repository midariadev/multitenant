<?php

namespace Midariadev\Multitenant\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Midariadev\Multitenant\Concerns\HasBusinesses;

class User extends Authenticatable
{
    use HasBusinesses;

    protected $table = 'users';
}
