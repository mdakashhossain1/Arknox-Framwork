<?php

namespace Tests\Feature;

use Arknox\Contracts\Console\Kernel;
use Arknox\Filesystem\Filesystem;
use Arknox\Foundation\Application;
use Arknox\Foundation\Bootstrap\LoadConfiguration;
use Arknox\Modules\ModuleRepository;
use Arknox\Native\Server\ServerBuilder;
use Modules\Shop\Http\Controllers\ShopController;
use Tests\TestCase;

class ModulesTest extends TestCase
{
    private static ?string $root = null;

    private string $modules;

    protected function setUp(): void
    {
        // Module classes stay loaded across tests, so every test uses the same directory.
        self::$root ??= dirname(__DIR__, 2) . '/storage/framework/testing/modules-' . bin2hex(random_bytes(4));
        $this->modules = self::$root;
        (new Filesystem())->copyDirectory(dirname(__DIR__) . '/fixtures/modules', $this->modules);

        parent::setUp();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->modules);

        parent::tearDown();
    }

    public function createApplication()
    {
        $app = require Application::inferBasePath() . '/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, fn ($app) => $app['config']->set('modules.path', $this->modules));
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    public function test_enabled_modules_are_discovered_and_disabled_ones_are_skipped(): void
    {
        $modules = $this->app->make(ModuleRepository::class);

        $this->assertSame(['Legacy', 'Shop'], array_keys($modules->all()));
        $this->assertSame(['Shop'], array_keys($modules->enabled()));
        $this->get('/legacy')->assertNotFound();
    }

    public function test_a_module_loads_its_classes_provider_config_views_translations_and_routes(): void
    {
        $this->assertTrue(class_exists(ShopController::class));
        $this->assertTrue($this->app->make('shop.registered'));
        $this->assertSame('Shop', config('shop.title'));
        $this->assertSame(3, config('shop.limits.items'));

        $this->get('/shop')->assertOk()->assertSee('<h1>Shop</h1>', false)->assertSee('Welcome to the shop');
        $this->getJson('/api/shop')->assertOk()->assertExactJson(['items' => 3]);
    }

    public function test_module_console_commands_are_registered(): void
    {
        $this->artisan('shop:report')->expectsOutput('items: 3')->assertSuccessful();
    }

    public function test_module_routes_compile_to_the_native_server(): void
    {
        $result = (new ServerBuilder($this->app))->compile();

        $this->assertContains('GET|HEAD /api/shop', $result['native']);
    }

    public function test_make_module_and_the_module_option_generate_into_the_module(): void
    {
        $this->artisan('make:module', ['name' => 'inventory'])->assertSuccessful();
        $this->artisan('make:module', ['name' => 'Inventory'])->assertFailed();
        $this->artisan('make:model', ['name' => 'Item', '--module' => 'Inventory', '--factory' => true, '--migration' => true])->assertSuccessful();
        $this->artisan('make:test', ['name' => 'ItemTest', '--module' => 'Inventory'])->assertSuccessful();

        $module = $this->modules . '/Inventory';
        $this->assertFileExists($module . '/module.json');
        $this->assertFileExists($module . '/routes/web.php');
        $this->assertStringContainsString('namespace Modules\Inventory\Models;', file_get_contents($module . '/app/Models/Item.php'));
        $this->assertStringContainsString('namespace Modules\Inventory\Database\Factories;', file_get_contents($module . '/database/factories/ItemFactory.php'));
        $this->assertStringContainsString('namespace Modules\Inventory\Tests\Feature;', file_get_contents($module . '/tests/Feature/ItemTest.php'));
        $this->assertCount(1, glob($module . '/database/migrations/*_create_items_table.php'));
    }

    public function test_the_module_option_rejects_an_unknown_module(): void
    {
        $this->expectExceptionMessage('The module [Missing] does not exist');

        $this->artisan('make:model', ['name' => 'Item', '--module' => 'Missing'])->run();
    }
}
