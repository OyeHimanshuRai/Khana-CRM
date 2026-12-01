<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * routes/web.php is split into routes/web/*.php, required in a fixed order (routes match top to bottom).
 * A file nobody requires is a whole section of the back office that silently stops existing, so every file is
 * required exactly once - and each section's best-known route is still there.
 */
class RouteFilesTest extends TestCase
{
    public function test_every_section_file_is_required_exactly_once(): void
    {
        $web = file_get_contents(base_path('routes/web.php'));

        foreach (glob(base_path('routes/web/*.php')) as $file) {
            $name = basename($file);

            $this->assertSame(1, substr_count($web, "require __DIR__.'/web/{$name}';"), "routes/web/{$name} is not required exactly once.");
        }

        $this->assertCount(substr_count($web, "require __DIR__.'/web/"), glob(base_path('routes/web/*.php')), 'web.php requires a file that does not exist.');
    }

    public function test_each_section_still_registers_its_routes(): void
    {
        foreach ([
            'admin.dashboard', 'admin.floors.index', 'admin.kitchen.index', 'admin.live-orders.index', 'admin.tenants.index',
            'admin.printers.index', 'admin.categories.index', 'admin.pos.terminal', 'admin.payments.index', 'admin.stock.index',
            'admin.events.index', 'admin.reports.index',
        ] as $name) {
            $this->assertTrue(Route::has($name), "The route {$name} is gone - a section file is not being loaded.");
        }
    }
}
