<?php

namespace Tests\Feature;

use App\Support\Csp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * The Content-Security-Policy (App\Support\Csp).
 *
 * Two kinds of check. Static ones read every view: nothing may carry an inline event handler, and every inline
 * script must carry the nonce - which is what lets the policy be enforced without breaking a screen. The rest
 * drive the middleware in each mode and the endpoint browsers report to.
 */
class ContentSecurityPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl('http://localhost');
        $this->seed();
    }

    /** @return array<int, string> */
    private function views(): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views')));

        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    public function test_no_view_carries_an_inline_event_handler(): void
    {
        $found = [];

        foreach ($this->views() as $file) {
            // Blade comments and PHP comments may talk about handlers; markup may not use them.
            $text = preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($file));

            if (preg_match_all('/<[a-z][^>]*\s(on(?:click|change|submit|load|error|input|keyup|keydown|mouseover|focus|blur))\s*=/i', (string) $text, $m)) {
                $found[] = str_replace(base_path().'/', '', $file).' ('.implode(', ', array_unique($m[1])).')';
            }
        }

        $this->assertSame([], $found, "Inline handlers are blocked by the policy. Use a data attribute from page-actions.js:\n".implode("\n", $found));
    }

    public function test_every_inline_script_carries_the_nonce(): void
    {
        $missing = [];

        foreach ($this->views() as $file) {
            // Blade comments, and the PHP comments inside the layout's script list, may mention tags.
            $text = preg_replace(['/\{\{--.*?--\}\}/s', '/\/\*.*?\*\//s'], '', (string) file_get_contents($file));

            preg_match_all('/<script\b([^>]*)>/i', (string) $text, $tags);

            foreach ($tags[1] as $attrs) {
                $external = (bool) preg_match('/\bsrc\s*=/i', $attrs);
                $data = (bool) preg_match('/type\s*=\s*"(application\/(ld\+)?json|text\/template)"/i', $attrs);

                if (! $external && ! $data && ! str_contains($attrs, '@nonce')) {
                    $missing[] = str_replace(base_path().'/', '', $file).' <script'.$attrs.'>';
                }
            }
        }

        $this->assertSame([], $missing, "These inline scripts would be blocked:\n".implode("\n", $missing));
    }

    public function test_the_pages_use_the_actions_script_and_it_exists(): void
    {
        $this->assertFileExists(public_path('assets/js/page-actions.js'));

        $this->get('/shop/'.\App\Models\Shop::query()->value('slug'))->assertSee('page-actions.js', false);
        $this->assertStringContainsString("'js/page-actions.js'", (string) file_get_contents(resource_path('views/admin/layouts/base.blade.php')));
    }

    public function test_enforce_mode_sends_a_nonce_policy_and_the_pages_carry_that_nonce(): void
    {
        config(['security.csp.mode' => 'enforce']);

        // The landing page carries several inline scripts.
        $response = $this->get('/')->assertOk();
        $policy = (string) $response->headers->get('Content-Security-Policy');

        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-([A-Za-z0-9_-]{16,})'/", $policy);
        $this->assertStringContainsString("object-src 'none'", $policy);
        $this->assertStringNotContainsString("'unsafe-inline' https://checkout", $policy);
        $this->assertStringNotContainsString('script-src \'self\' \'unsafe-inline\'', $policy);
        $this->assertNull($response->headers->get('Content-Security-Policy-Report-Only'));

        preg_match("/'nonce-([A-Za-z0-9_-]+)'/", $policy, $m);
        $this->assertStringContainsString('nonce="'.$m[1].'"', $response->getContent());
    }

    public function test_each_request_gets_its_own_nonce(): void
    {
        config(['security.csp.mode' => 'enforce']);

        $a = $this->get('/login')->headers->get('Content-Security-Policy');
        $b = $this->get('/login')->headers->get('Content-Security-Policy');

        $this->assertNotSame($a, $b);
    }

    public function test_report_mode_blocks_nothing_and_only_reports(): void
    {
        config(['security.csp.mode' => 'report']);

        $response = $this->get('/login')->assertOk();

        $this->assertStringContainsString('script-src', (string) $response->headers->get('Content-Security-Policy-Report-Only'));
        $this->assertStringContainsString('report-uri /api/v1/csp-report', (string) $response->headers->get('Content-Security-Policy-Report-Only'));
        // The always-on cheap directives stay, and carry no script restriction that could break a page.
        $this->assertStringNotContainsString('script-src', (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_off_mode_sends_only_the_cheap_directives(): void
    {
        config(['security.csp.mode' => 'off']);

        $response = $this->get('/login')->assertOk();

        $this->assertNull($response->headers->get('Content-Security-Policy-Report-Only'));
        $this->assertSame("object-src 'none'; base-uri 'self'; frame-ancestors 'self'", $response->headers->get('Content-Security-Policy'));
    }

    public function test_an_unknown_mode_falls_back_to_reporting(): void
    {
        config(['security.csp.mode' => 'banana']);

        $this->assertSame('report', Csp::mode());
    }

    public function test_an_api_answer_carries_no_page_policy(): void
    {
        config(['security.csp.mode' => 'enforce']);

        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertStringNotContainsString('script-src', (string) $this->getJson('/api/v1/me')->headers->get('Content-Security-Policy'));
    }

    public function test_the_live_kitchen_socket_is_allowed_when_reverb_is_on(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.options.host' => 'restroone.tech',
            'broadcasting.connections.reverb.options.port' => 443,
            'broadcasting.connections.reverb.options.scheme' => 'https',
        ]);

        $this->assertStringContainsString('wss://restroone.tech', Csp::policy(request()));
    }

    /* ----------------------------------------------------- the report endpoint */

    public function test_a_report_is_logged_trimmed_and_answered_with_nothing(): void
    {
        $channel = \Mockery::mock();
        $channel->shouldReceive('info')->once()->withArgs(function (string $message, array $context) {
            return $message === 'csp'
                && $context['directive'] === 'script-src-elem'
                && $context['blocked'] === 'https://evil.example/x.js'
                && $context['page'] === '/dashboard'
                && ! str_contains(json_encode($context), 'token=secret');
        });
        \Illuminate\Support\Facades\Log::shouldReceive('channel')->with('csp')->once()->andReturn($channel);

        $body = json_encode(['csp-report' => [
            'violated-directive' => 'script-src-elem', 'blocked-uri' => 'https://evil.example/x.js?token=secret',
            'document-uri' => 'http://localhost/dashboard?token=secret', 'line-number' => 12,
        ]]);

        $this->call('POST', '/api/v1/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], $body)->assertNoContent();
    }

    public function test_extension_noise_and_garbage_are_ignored_quietly(): void
    {
        \Illuminate\Support\Facades\Log::shouldReceive('channel')->never();

        $noise = json_encode(['csp-report' => ['blocked-uri' => 'chrome-extension://abc/inject.js', 'violated-directive' => 'script-src']]);
        $this->call('POST', '/api/v1/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'], $noise)->assertNoContent();
        $this->call('POST', '/api/v1/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/json'], 'not json at all')->assertNoContent();
    }
}
