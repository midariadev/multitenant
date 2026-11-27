<?php

use Midariadev\Multitenant\Testing\InteractsWithMultitenant;
use Midariadev\Multitenant\Tests\TestCase;

pest()->extend(TestCase::class)->use(InteractsWithMultitenant::class)->in(__DIR__.'/Feature');
