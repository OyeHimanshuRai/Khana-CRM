<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** The owner's phone app page and its manifest. The screens themselves are drawn by owner-app.js from the API. */
class OwnerAppPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl('http://localhost');
        $this->seed();
    }

    public function test_the_page_opens_without_a_sign_in_and_is_kept_out_of_search(): void
    {
        $this->get('/owner-app')
            ->assertOk()
            ->assertSee('noindex', false)
            ->assertSee('owner-app.webmanifest', false)
            ->assertSee('owner-app.js', false)
            ->assertSee('data-api="http://localhost/api/v1"', false)
            ->assertHeader('Cache-Control', 'no-cache, private');
    }

    public function test_the_app_installs_beside_the_staff_app(): void
    {
        $owner = $this->get('/owner-app.webmanifest')->assertOk();
        $staff = $this->get('/app.webmanifest')->assertOk();

        $this->assertStringContainsString('manifest+json', (string) $owner->headers->get('Content-Type'));
        $owner->assertJsonPath('display', 'standalone')->assertJsonPath('start_url', '/owner-app?source=pwa')->assertJsonPath('scope', '/owner-app');
        $this->assertNotSame($staff->json('id'), $owner->json('id'));
        $this->assertContains('192x192', collect($owner->json('icons'))->pluck('sizes')->all());
    }

    public function test_the_script_never_writes_server_text_as_html(): void
    {
        $js = file_get_contents(public_path('assets/js/owner-app.js'));

        $this->assertStringNotContainsString('innerHTML', $js);
        $this->assertStringNotContainsString('insertAdjacentHTML', $js);
        $this->assertStringNotContainsString('document.write', $js);
        $this->assertStringContainsString('/auth/login', $js);
    }
}
