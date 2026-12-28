<?php

namespace Tests\Feature\Platform;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Platform\Concerns\SetsUpPlatformData;
use Tests\TestCase;

/** What a page is rendered with stays on the server (AppServiceProvider). */
class BrowserCallsTest extends TestCase
{
    use RefreshDatabase, SetsUpPlatformData;

    public static function renderMethods(): array
    {
        return [['with'], ['WITH'], ['rendering'], ['rendered']];
    }

    #[DataProvider('renderMethods')]
    public function test_a_browser_cannot_call_the_methods_a_page_renders_with(string $method): void
    {
        $school = $this->makeSchool();
        $student = $this->makeVerifiedStudent($school);

        $page = Volt::actingAs($this->makeSchoolAdmin($school))
            ->test('academic-records.index', ['school' => $school])
            ->assertOk()->assertSee($student->name)
            ->call($method)->assertForbidden();

        $this->assertStringNotContainsString($student->email, json_encode($page->effects));
    }

    public function test_a_guest_is_refused_at_the_real_endpoint_and_the_page_still_works(): void
    {
        $school = $this->makeSchool();
        $html = $this->get(route('schools.index'))->assertOk()->assertSee($school->name)->getContent();
        preg_match_all('/wire:snapshot="([^"]+)"/', $html, $found);
        $snapshot = collect($found[1])->map(fn (string $s): string => html_entity_decode($s, ENT_QUOTES))
            ->first(fn (string $s): bool => json_decode($s, true)['memo']['name'] === 'schools.index');

        $send = fn (array $calls) => $this->withHeader('X-Livewire', 'true')->postJson(Livewire::getUpdateUri(), [
            'components' => [['snapshot' => $snapshot, 'updates' => (object) [], 'calls' => $calls]],
        ]);

        $send([['path' => '', 'method' => 'with', 'params' => []]])->assertForbidden();
        $send([])->assertOk()->assertSee($school->name);
    }
}
