<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Pennant\Contracts\FeatureScopeable;
use Laravel\Pennant\Contracts\FeatureScopeCascadeable;
use Laravel\Pennant\Contracts\FeatureScopeSerializeable;
use Laravel\Pennant\Events\UnexpectedNullScopeEncountered;
use Laravel\Pennant\Feature;
use Laravel\Pennant\GlobalScope;
use Tests\TestCase;

class CascadingScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('pennant.default', 'array');
    }

    public function test_feature_is_active_when_any_scope_in_the_cascade_is_active()
    {
        Feature::define('foo', fn () => false);
        $acme = new CascadingOrganization('acme');
        $tim = new CascadingUser('tim', $acme);
        $jess = new CascadingUser('jess', new CascadingOrganization('other'));

        $this->assertFalse(Feature::for($tim)->active('foo'));

        Feature::for($acme)->activate('foo');

        $this->assertTrue(Feature::for($tim)->active('foo'));
        $this->assertTrue(Feature::for($acme)->active('foo'));
        $this->assertFalse(Feature::for($jess)->active('foo'));
        $this->assertFalse(Feature::globally()->active('foo'));

        Feature::for($acme)->deactivate('foo');
        Feature::globally()->activate('foo');

        $this->assertTrue(Feature::for($tim)->active('foo'));
        $this->assertTrue(Feature::for($jess)->active('foo'));
        $this->assertTrue(Feature::for($acme)->active('foo'));

        Feature::globally()->deactivate('foo');
        Feature::for($tim)->activate('foo');

        $this->assertTrue(Feature::for($tim)->active('foo'));
        $this->assertFalse(Feature::for($acme)->active('foo'));
        $this->assertFalse(Feature::globally()->active('foo'));
    }

    public function test_broadest_active_value_wins()
    {
        Feature::define('foo', fn () => false);
        $acme = new CascadingOrganization('acme');
        $tim = new CascadingUser('tim', $acme);

        Feature::for($tim)->activate('foo', 'user-value');
        $this->assertSame('user-value', Feature::for($tim)->value('foo'));

        Feature::for($acme)->activate('foo', 'organization-value');
        $this->assertSame('organization-value', Feature::for($tim)->value('foo'));
        $this->assertSame(['foo' => ['organization-value']], Feature::for($tim)->load('foo'));

        Feature::globally()->activate('foo', 'global-value');
        $this->assertSame('global-value', Feature::for($tim)->value('foo'));
        $this->assertSame('global-value', Feature::for($acme)->value('foo'));
    }

    public function test_writes_only_touch_the_given_scope()
    {
        Feature::define('foo', fn () => false);
        $acme = new CascadingOrganization('acme');
        $tim = new CascadingUser('tim', $acme);

        Feature::for($acme)->activate('foo');
        Feature::for($tim)->deactivate('foo');

        $this->assertTrue(Feature::for($tim)->active('foo'));
        $this->assertTrue(Feature::for($acme)->active('foo'));

        Feature::for($acme)->forget('foo');

        $this->assertFalse(Feature::for($tim)->active('foo'));
    }

    public function test_every_scope_in_the_cascade_is_resolved_once_broadest_first()
    {
        $resolved = [];
        Feature::define('foo', function ($scope) use (&$resolved) {
            $resolved[] = Feature::serializeScope($scope);

            return false;
        });
        $acme = new CascadingOrganization('acme');

        Feature::for(new CascadingUser('tim', $acme))->active('foo');
        Feature::for(new CascadingUser('tim', $acme))->active('foo');
        Feature::for($acme)->active('foo');
        Feature::globally()->active('foo');

        $this->assertSame(['__laravel_global', 'organization|acme', 'user|tim'], $resolved);
    }

    public function test_eager_loading_resolves_shared_scopes_once()
    {
        $resolved = [];
        Feature::define('foo', function ($scope) use (&$resolved) {
            $resolved[] = Feature::serializeScope($scope);

            return $scope instanceof CascadingOrganization;
        });
        $acme = new CascadingOrganization('acme');
        $tim = new CascadingUser('tim', $acme);
        $jess = new CascadingUser('jess', $acme);

        $this->assertSame(['foo' => [true, true]], Feature::for([$tim, $jess])->load('foo'));
        $this->assertTrue(Feature::for($tim)->active('foo'));
        $this->assertTrue(Feature::for($jess)->active('foo'));
        Feature::for(new CascadingUser('taylor', $acme))->loadMissing('foo');

        $this->assertSame(['__laravel_global', 'organization|acme', 'user|tim', 'user|jess', 'user|taylor'], $resolved);
    }

    public function test_eager_loading_cascades_from_the_database_in_one_select()
    {
        Config::set('pennant.default', 'database');
        Feature::define('foo', fn ($scope) => $scope instanceof CascadingOrganization ? 'organization-value' : false);
        $acme = new CascadingOrganization('acme');
        $tim = new CascadingUser('tim', $acme);
        $jess = new CascadingUser('jess', $acme);
        DB::enableQueryLog();

        Feature::for([$tim, $jess])->load('foo');
        $this->assertSame('organization-value', Feature::for($tim)->value('foo'));
        $this->assertSame('organization-value', Feature::for($jess)->value('foo'));

        $this->assertCount(2, DB::getQueryLog());
        $this->assertSame(
            ['__laravel_global', 'organization|acme', 'user|jess', 'user|tim'],
            DB::table('features')->orderBy('scope')->pluck('scope')->all(),
        );
    }

    public function test_scopes_the_resolver_does_not_accept_are_skipped()
    {
        Feature::define('user-only', fn (CascadingUser $user) => false);
        Feature::define('organization-only', fn (CascadingOrganization $organization) => $organization->id === 'acme');
        $acme = new CascadingOrganization('acme');
        $tim = new CascadingUser('tim', $acme);

        Feature::for($acme)->activate('user-only');
        Feature::globally()->activate('organization-only');

        $this->assertFalse(Feature::for($tim)->active('user-only'));
        $this->assertTrue(Feature::for($tim)->active('organization-only'));
        $this->assertFalse(Feature::for(new CascadingUser('jess', new CascadingOrganization('other')))->active('organization-only'));
        $this->assertSame(['user-only' => false, 'organization-only' => true], Feature::for($tim)->all());
    }

    public function test_missing_scopes_in_the_cascade_are_skipped()
    {
        Event::fake([UnexpectedNullScopeEncountered::class]);
        $resolved = [];
        Feature::define('foo', function ($scope) use (&$resolved) {
            $resolved[] = Feature::serializeScope($scope);

            return false;
        });

        $this->assertFalse(Feature::for(new CascadingUser('tim', null))->active('foo'));

        $this->assertSame(['__laravel_global', 'user|tim'], $resolved);
        Event::assertNotDispatched(UnexpectedNullScopeEncountered::class);
    }

    public function test_cascaded_scopes_are_resolved_to_their_identifiers()
    {
        $resolved = [];
        Feature::define('foo', function ($scope) use (&$resolved) {
            $resolved[] = $scope;

            return $scope === 'team|acme';
        });

        $this->assertTrue(Feature::for(new CascadingUser('tim', new CascadingTeam('acme')))->active('foo'));

        $this->assertInstanceOf(GlobalScope::class, $resolved[0]);
        $this->assertSame('team|acme', $resolved[1]);
    }

    public function test_before_hook_decides_each_scope_it_accepts()
    {
        Feature::define(CascadingFeatureWithBeforeHook::class);
        $acme = new CascadingOrganization('acme');

        CascadingFeatureWithBeforeHook::$before = fn (CascadingUser $user) => $user->id === 'tim' ? 'before-value' : null;

        $this->assertSame('before-value', Feature::for(new CascadingUser('tim', $acme))->value(CascadingFeatureWithBeforeHook::class));
        $this->assertFalse(Feature::for(new CascadingUser('jess', $acme))->value(CascadingFeatureWithBeforeHook::class));

        Feature::flushCache();
        Feature::for($acme)->activate(CascadingFeatureWithBeforeHook::class, 'organization-value');

        $this->assertSame('organization-value', Feature::for(new CascadingUser('tim', $acme))->value(CascadingFeatureWithBeforeHook::class));
    }
}

class CascadingOrganization implements FeatureScopeCascadeable, FeatureScopeSerializeable
{
    public function __construct(public string $id)
    {
        //
    }

    public function featureScopeCascade(): array
    {
        return [new GlobalScope];
    }

    public function featureScopeSerialize(): string
    {
        return "organization|{$this->id}";
    }
}

class CascadingTeam implements FeatureScopeable
{
    public function __construct(public string $id)
    {
        //
    }

    public function toFeatureIdentifier(string $driver): mixed
    {
        return "team|{$this->id}";
    }
}

class CascadingUser implements FeatureScopeCascadeable, FeatureScopeSerializeable
{
    public function __construct(public string $id, public CascadingOrganization|CascadingTeam|null $organization)
    {
        //
    }

    public function featureScopeCascade(): array
    {
        return [new GlobalScope, $this->organization];
    }

    public function featureScopeSerialize(): string
    {
        return "user|{$this->id}";
    }
}

class CascadingFeatureWithBeforeHook
{
    public static $before;

    public function resolve(mixed $scope)
    {
        return false;
    }

    public function before(CascadingUser $user)
    {
        return (static::$before)($user);
    }
}
