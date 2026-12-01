<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Tests\TestCase;

/**
 * A URL that names a record by id is only as safe as the query that finds it.
 *
 * Every model a route binds either carries a global scope (company / branch / the account's own), or
 * defines its own resolveRouteBindingQuery(), or is on the short list below - each entry with the reason
 * it is safe. A NEW model that binds from a URL with none of those fails here, so the decision "who may
 * reach this by id?" is made when the route is written, not found later as one company's data in
 * another's hands.
 */
class RouteBindingScopeTest extends TestCase
{
    /** model => why a route may bind it with no scope of its own */
    private const REVIEWED = [
        // The platform's own content and settings: every route is behind a platform-only permission
        // (App\Support\PlatformAbilities) that a company's account is refused.
        'DemoRequest' => 'platform leads; platform-only permission',
        'EmailLog' => 'platform mail log; platform-only permission',
        'Event' => 'landing content; platform-only permission',
        'Faq' => 'landing content; platform-only permission',
        'Page' => 'landing content; platform-only permission',
        'Service' => 'landing content; platform-only permission',
        'Slider' => 'landing content; platform-only permission',
        'Role' => 'roles are shared by every company and defined by the platform only',
        'License' => 'issued and revoked by the platform only',
        // Shared catalogues a company may read but not change (CrossTenantAccessTest).
        'TaxRate' => 'shared slab list; read-only for a company',
        'Unit' => 'shared unit list; read-only for a company',
        // Scoped by the controller, and covered by tests.
        'Address' => 'AddressController::authoriseAddress checks customer and shop',
        'ProductImage' => 'always nested under a scoped Product, and its product_id is compared',
        'SubscriptionPayment' => 'BillingController::invoice compares tenant_id',
        'SupportTicket' => 'SupportTicketController limits tickets to the company',
    ];

    /** @return array<string, array{class: class-string<Model>, routes: array<int, string>}> */
    private function boundModels(): array
    {
        $bound = [];

        foreach (Route::getRoutes() as $route) {
            $action = $route->getActionName();

            if (! str_contains($action, '@')) {
                continue;
            }

            [$controller, $method] = explode('@', $action);

            if (! class_exists($controller) || ! method_exists($controller, $method)) {
                continue;
            }

            foreach ((new ReflectionMethod($controller, $method))->getParameters() as $parameter) {
                $type = $parameter->getType();

                if ($type === null || $type->isBuiltin() || ! is_subclass_of($type->getName(), Model::class)) {
                    continue;
                }

                $name = class_basename($type->getName());
                $bound[$name]['class'] = $type->getName();
                $bound[$name]['routes'][] = implode('|', array_diff($route->methods(), ['HEAD'])).' /'.$route->uri();
            }
        }

        return $bound;
    }

    public function test_every_model_a_url_binds_is_scoped_or_reviewed(): void
    {
        $unreviewed = [];

        foreach ($this->boundModels() as $name => $info) {
            $class = $info['class'];
            $ownBinding = (new ReflectionMethod($class, 'resolveRouteBindingQuery'))->getDeclaringClass()->getName() !== Model::class;

            if ((new $class())->getGlobalScopes() === [] && ! $ownBinding && ! isset(self::REVIEWED[$name])) {
                $unreviewed[$name] = $info['routes'];
            }
        }

        $this->assertSame(
            [],
            $unreviewed,
            "These models are bound from a URL with no scope. Give the model a global scope or a resolveRouteBindingQuery(), "
            ."or add it to REVIEWED with the reason it is safe:\n".json_encode($unreviewed, JSON_PRETTY_PRINT)
        );
    }

    public function test_the_reviewed_list_has_no_stale_entries(): void
    {
        $bound = $this->boundModels();

        foreach (array_keys(self::REVIEWED) as $name) {
            $this->assertArrayHasKey($name, $bound, "REVIEWED lists {$name}, which no route binds any more - remove it.");
        }
    }
}
