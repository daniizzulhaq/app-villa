<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\BookingPlatform;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DashboardFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBase();
        $this->travelTo(Carbon::parse('2026-12-05 12:00:00'));
        $this->actingAs($this->makeUser(UserRole::Master));
    }

    public function test_changing_month_keeps_the_selected_year_villa_and_platform(): void
    {
        $villa = $this->makeVilla();
        $platform = BookingPlatform::where('slug', 'airbnb')->firstOrFail();
        $filters = ['year' => '2026', 'month' => '12', 'villa' => (string) $villa->id, 'platform' => (string) $platform->id];

        foreach (['12', '11', '0', '1'] as $month) {
            $filters['month'] = $month;
            $response = $this->get(route('dashboard', $filters));
            $response->assertOk();

            // A browser resubmits the selected options on the next change.
            foreach ($filters as $name => $value) {
                $this->assertSelected($response, $name, $value);
            }
        }
    }

    public function test_valid_years_outside_the_recent_options_stay_selected(): void
    {
        foreach (['2020', '2028'] as $year) {
            $response = $this->get(route('dashboard', ['year' => $year, 'month' => '0']));
            $response->assertOk()->assertSee('Tahun '.$year);
            $this->assertSelected($response, 'year', $year);
            $this->assertSelected($response, 'month', '0');
        }
    }

    public function test_malformed_year_is_rejected_before_building_financial_data(): void
    {
        $this->from(route('dashboard'))->get(route('dashboard', ['year' => '20027', 'month' => '12']))
            ->assertRedirect(route('dashboard'))->assertSessionHasErrors('year');
    }

    private function assertSelected(TestResponse $response, string $name, string $value): void
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $options = (new \DOMXPath($dom))->query('//select[@name="'.$name.'"]/option[@selected]');

        $this->assertCount(1, $options, 'The '.$name.' filter must keep its selected value.');
        $this->assertSame($value, $options->item(0)->getAttribute('value'));
    }
}
