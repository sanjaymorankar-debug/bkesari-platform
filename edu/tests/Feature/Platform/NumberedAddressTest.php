<?php

namespace Tests\Feature\Platform;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/**
 * An address whose id is not a number the database can hold is not found.
 * PostgreSQL raises an error on comparing one, which was an error page.
 * SQLite compares anything, so only PostgreSQL shows that error itself.
 */
class NumberedAddressTest extends TestCase
{
    use RefreshDatabase, SetsUpPlatformData;

    /** Parameters of this app's addresses that are text, or checked by a signature before any query. */
    private const NOT_NUMBERS = ['token', 'id', 'hash'];

    public function test_every_id_in_an_address_must_be_a_number(): void
    {
        $checked = 0;

        foreach ($this->pages() as $route) {
            foreach (array_diff($route->parameterNames(), self::NOT_NUMBERS) as $name) {
                $this->assertSame('[0-9]{1,18}', $route->wheres[$name] ?? null, $route->uri().' {'.$name.'}: add it to Route::patterns in routes/web.php');
                $checked++;
            }
        }

        $this->assertGreaterThanOrEqual(32, $checked);
    }

    public function test_an_address_without_a_usable_number_is_not_found(): void
    {
        $tried = 0;
        $admin = $this->makeDistrictOfficer($this->makeSchool());
        $admin->assignRole('system_admin');

        foreach ([false, true] as $signedIn) {
            if ($signedIn) {
                $this->actingAs($admin);
            }

            foreach ($this->pages() as $route) {
                $names = array_diff($route->parameterNames(), self::NOT_NUMBERS);

                foreach ($names === [] ? [] : ['abc', '1x', '-1', '99999999999999999999'] as $bad) {
                    $path = '/'.preg_replace('/\{\w+\}/', $bad, $route->uri());
                    $this->assertSame(404, $this->get($path)->status(), $path);
                    $tried++;
                }
            }
        }

        $this->assertGreaterThan(200, $tried);
    }

    public function test_a_real_number_still_opens_the_page(): void
    {
        $school = $this->makeSchool();
        $student = $this->makeVerifiedStudent($school);

        $this->get('/schools/'.$school->id)->assertOk();
        $this->get('/schools/'.$school->id.'/improvement')->assertOk();
        $this->get('/schools/register')->assertOk();
        $this->get('/schools/999999999999999999')->assertNotFound();
        $this->get('/growth/'.$student->id)->assertRedirect(route('login'));
        $this->actingAs($student)->get('/growth/'.$student->id)->assertOk();
    }

    /** @return list<RoutingRoute> this app's own pages that have something to fill in */
    private function pages(): array
    {
        return array_values(array_filter(
            Route::getRoutes()->getRoutes(),
            fn (RoutingRoute $route): bool => in_array('GET', $route->methods(), true)
                && $route->parameterNames() !== []
                && $route->getName() !== null
                && ! str_starts_with($route->getName(), 'storage.')
                && ! str_contains($route->uri(), 'livewire'),
        ));
    }
}
