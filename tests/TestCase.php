<?php

namespace Midariadev\Multitenant\Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as LaravelTestCase;
use Illuminate\Support\Facades\Schema;
use Midariadev\Multitenant\MultitenantServiceProvider;
use Midariadev\Multitenant\Tests\Fixtures\User;

abstract class TestCase extends LaravelTestCase
{

    private ?string $testApplicationPath = null;

    public function createApplication(): Application
    {
        $this->testApplicationPath = sys_get_temp_dir().'/multitenant-pest-'.bin2hex(random_bytes(8));
        mkdir($this->testApplicationPath.'/bootstrap/cache', 0777, true);
        mkdir($this->testApplicationPath.'/database/migrations', 0777, true);
        touch($this->testApplicationPath.'/.env');

        $app = Application::configure(basePath: $this->testApplicationPath)
            ->withRouting(using: static function (): void {})
            ->withExceptions()
            ->withMiddleware()
            ->withProviders([MultitenantServiceProvider::class])
            ->create();

        $app->make(Kernel::class)->bootstrap();

        config([
            'app.url' => 'https://multitenant.test',
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array',
            'session.driver' => 'array',
            'multitenant.user_model' => User::class,
            'auth.providers.users.model' => User::class,
        ]);

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamps();
        });

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            if ($this->testApplicationPath !== null) {
                (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($this->testApplicationPath);
            }
        }
    }
}
