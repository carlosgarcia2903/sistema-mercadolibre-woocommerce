<?php

namespace Tests\Feature;

use App\Models\ShippingMethod;
use App\Models\SiteSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SiteDefaultsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_loads_the_defaults_without_overwriting_edits(): void
    {
        Storage::fake('public');
        ShippingMethod::query()->delete();

        $this->artisan('site:defaults', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, ShippingMethod::count());

        $this->artisan('site:defaults')->assertSuccessful();
        $this->assertNotEmpty(SiteSetting::read('menu_header'));
        $blue = ShippingMethod::where('name', 'Blue Express')->firstOrFail();
        $this->assertTrue($blue->usesRates());
        $image = SiteSetting::read('home')['hero']['image'];
        Storage::disk('public')->assertExists($image);

        $total = ShippingMethod::count();
        $blue->update(['bulk_over_units' => 99]);
        $this->artisan('site:defaults')->assertSuccessful();
        $this->assertSame($total, ShippingMethod::count());
        $this->assertSame(99, $blue->refresh()->bulk_over_units);
    }
}
