<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Contracts\FeatureScopeable;
use Laravel\Pennant\Contracts\FeatureScopeSerializeable;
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

        CascadingFeature::$resolve = fn () => false;
        CascadingFeature::$before = fn () => null;
    }

    public function test_feature_is_active_when_any_scope_in_the_cascade_is_active()
    {
        $acme = new CascadingOrganization('acme');
        $tim = new CascadingUser('tim', $acme);
        $jess = new CascadingUser('jess', new CascadingOrganization('other'));

        $this->assertFalse(Feature::for($tim)->active(CascadingFeature::class));

        Feature::for($acme)->activate(CascadingFeature::class);

        $this->assertTrue(Feature::for($tim)->active(CascadingFeature::class));
        $this->assertTrue(Feature::for($acme)->active(CascadingFeature::class));
        $this->assertFalse(Feature::for($jess)->active(CascadingFeature::class));
        $this->assertFalse(Feature::globally()->active(CascadingFeature::class));

        Feature::for($acme)->deactivate(CascadingFeature::class);
        Feature::globally()->activate(CascadingFeature::class);

        $this->assertTrue(Feature::for($tim)->active(CascadingFeature::class));
        $this->assertTrue(Feature::for($jess)->active(CascadingFeature::class));
        $this->assertTrue(Feature::for($acme)->active(CascadingFeature::class));

        Feature::globally()->deactivate(CascadingFeature::class);
        Feature::for($tim)->activate(CascadingFeature::class);

        $this->assertTrue(Feature::for($tim)->active(CascadingFeature::class));
        $this->assertFalse(Feature::for($acme)->active(CascadingFeature::class));
        $this->assertFalse(Feature::globally()->active(CascadingFeature::class));
    }

    public function test_only_features_with_a_cascade_cascade()
    {
        Feature::define('closure', fn () => false);
        Feature::define(CascadingFeatureWithoutCascade::class);
        $acme = new CascadingOrganization('acme');
        $tim = new CascadingUser('tim', $acme);

        Feature::for($acme)->activate(['closure', CascadingFeatureWithoutCascade::class, CascadingFeature::class]);

        $this->assertFalse(Feature::for($tim)->active('closure'));
        $this->assertFalse(Feature::for($tim)->active(CascadingFeatureWithoutCascade::class));
        $this->assertTrue(Feature::for($tim)->active(CascadingFeature::class));
    }

    public function test_first_active_value_in_the_cascade_wins()
    {
        $acme = new CascadingOrganization('acme');
        $tim = new CascadingUser('tim', $acme);

        Feature::for($tim)->activate([CascadingFeature::class, CascadingFeatureMostSpecificFirst::class], 'user-value');
        $this->assertSame('user-value', Feature::for($tim)->value(CascadingFeature::class));

        Feature::for($acme)->activate([CascadingFeature::class, CascadingFeatureMostSpecificFirst::class], 'organization-value');
        $this->assertSame('organization-value', Feature::for($tim)->value(CascadingFeature::class));
        $this->assertSame([CascadingFeature::class => ['organization-value']], Feature::for($tim)->load(CascadingFeature::class));

        Feature::globally()->activate([CascadingFeature::class, CascadingFeatureMostSpecificFirst::class], 'global-value');
        $this->assertSame('global-value', Feature::for($tim)->value(CascadingFeature::class));
        $this->assertSame('global-value', Feature::for($acme)->value(CascadingFeature::class));

        $this->assertSame('user-value', Feature::for($tim)->value(CascadingFeatureMostSpecificFirst::class));
        $this->assertSame('organization-value', Feature::for($acme)->value(CascadingFeatureMostSpecificFirst::class));
    }

    public function test_writes_only_touch_the_given_scope()
    {
        $acme = new CascadingOrganization('acme');
        $tim = new CascadingUser('tim', $acme);

        Feature::for($acme)->activate(CascadingFeature::class);
        Feature::for($tim)->deactivate(CascadingFeature::class);

        $this->assertTrue(Feature::for($tim)->active(CascadingFeature::class));
        $this->assertTrue(Feature::for($acme)->active(CascadingFeature::class));

        Feature::for($acme)->forget(CascadingFeature::class);

        $this->assertFalse(Feature::for($tim)->active(CascadingFeature::class));
    }

    public function test_every_scope_in_the_cascade_is_resolved_once_in_order()
    {
        $resolved = [];
        CascadingFeature::$resolve = function ($scope) use (&$resolved) {
            $resolved[] = Feature::serializeScope($scope);

            return false;
        };
        $acme = new CascadingOrganization('acme');

        Feature::for(new CascadingUser('tim', $acme))->active(CascadingFeature::class);
        Feature::for(new CascadingUser('tim', $acme))->active(CascadingFeature::class);
        Feature::for($acme)->active(CascadingFeature::class);
        Feature::globally()->active(CascadingFeature::class);

        $this->assertSame(['__laravel_global', 'organization|acme', 'user|tim'], $resolved);
    }

    public function test_eager_loading_resolves_shared_scopes_once()
    {
        $resolved = [];
        CascadingFeature::$resolve = function ($scope) use (&$resolved) {
            $resolved[] = Feature::serializeScope($scope);

            return $scope instanceof CascadingOrganization;
        };
        $acme = new CascadingOrganization('acme');
        $tim = new CascadingUser('tim', $acme);
        $jess = new CascadingUser('jess', $acme);

        $this->assertSame([CascadingFeature::class => [true, true]], Feature::for([$tim, $jess])->load(CascadingFeature::class));
        $this->assertTrue(Feature::for($tim)->active(CascadingFeature::class));
        $this->assertTrue(Feature::for($jess)->active(CascadingFeature::class));
        Feature::for(new CascadingUser('taylor', $acme))->loadMissing(CascadingFeature::class);

        $this->assertSame(['__laravel_global', 'organization|acme', 'user|tim', 'user|jess', 'user|taylor'], $resolved);
    }

    public function test_eager_loading_cascades_from_the_database_in_one_select()
    {
        Config::set('pennant.default', 'database');
        CascadingFeature::$resolve = fn ($scope) => $scope instanceof CascadingOrganization ? 'organization-value' : false;
        $acme = new CascadingOrganization('acme');
        $tim = new CascadingUser('tim', $acme);
        $jess = new CascadingUser('jess', $acme);
        Feature::define(CascadingFeature::class);
        DB::enableQueryLog();

        Feature::for([$tim, $jess])->load(CascadingFeature::class);
        $this->assertSame('organization-value', Feature::for($tim)->value(CascadingFeature::class));
        $this->assertSame('organization-value', Feature::for($jess)->value(CascadingFeature::class));

        $this->assertCount(2, DB::getQueryLog());
        $this->assertSame(
            ['__laravel_global', 'organization|acme', 'user|jess', 'user|tim'],
            DB::table('features')->orderBy('scope')->pluck('scope')->all(),
        );
    }

    public function test_cascade_is_skipped_for_scopes_it_does_not_accept()
    {
        $acme = new CascadingOrganization('acme');

        Feature::globally()->activate(CascadingUserFeature::class);

        $this->assertTrue(Feature::for(new CascadingUser('tim', $acme))->active(CascadingUserFeature::class));
        $this->assertFalse(Feature::for($acme)->active(CascadingUserFeature::class));
        $this->assertFalse(Feature::for(null)->active(CascadingUserFeature::class));
    }

    public function test_given_scope_is_checked_last_when_the_cascade_omits_it()
    {
        $tim = new CascadingUser('tim', new CascadingOrganization('acme'));
        $jess = new CascadingUser('jess', new CascadingOrganization('other'));

        $this->assertTrue(Feature::for($tim)->active(CascadingOrganizationFeature::class));
        $this->assertFalse(Feature::for($jess)->active(CascadingOrganizationFeature::class));
        $this->assertSame([CascadingOrganizationFeature::class => true], Feature::for($tim)->all());

        Feature::for($tim)->activate(CascadingOrganizationFeature::class, 'user-value');
        Feature::for($jess)->activate(CascadingOrganizationFeature::class, 'user-value');

        $this->assertTrue(Feature::for($tim)->value(CascadingOrganizationFeature::class));
        $this->assertSame('user-value', Feature::for($jess)->value(CascadingOrganizationFeature::class));
    }

    public function test_null_scopes_in_the_cascade_are_checked()
    {
        $resolved = [];
        CascadingFeature::$resolve = function ($scope) use (&$resolved) {
            $resolved[] = Feature::serializeScope($scope);

            return false;
        };
        $tim = new CascadingUser('tim', null);

        $this->assertFalse(Feature::for($tim)->active(CascadingFeature::class));
        $this->assertSame(['__laravel_global', '__laravel_null', 'user|tim'], $resolved);

        Feature::for(null)->activate(CascadingFeature::class, 'null-value');

        $this->assertSame('null-value', Feature::for($tim)->value(CascadingFeature::class));
        $this->assertFalse(Feature::for(new CascadingUser('jess', new CascadingOrganization('acme')))->value(CascadingFeature::class));
    }

    public function test_cascaded_scopes_are_resolved_to_their_identifiers()
    {
        $resolved = [];
        CascadingFeature::$resolve = function ($scope) use (&$resolved) {
            $resolved[] = $scope;

            return $scope === 'team|acme';
        };

        $this->assertTrue(Feature::for(new CascadingUser('tim', new CascadingTeam('acme')))->active(CascadingFeature::class));

        $this->assertInstanceOf(GlobalScope::class, $resolved[0]);
        $this->assertSame('team|acme', $resolved[1]);
    }

    public function test_before_hook_runs_for_each_scope_in_the_cascade()
    {
        $acme = new CascadingOrganization('acme');
        CascadingFeature::$before = fn ($scope) => $scope === $acme ? 'before-value' : null;

        $this->assertSame('before-value', Feature::for(new CascadingUser('tim', $acme))->value(CascadingFeature::class));
        $this->assertFalse(Feature::for(new CascadingUser('jess', new CascadingOrganization('other')))->value(CascadingFeature::class));

        Feature::globally()->activate(CascadingFeature::class, 'global-value');

        $this->assertSame('global-value', Feature::for(new CascadingUser('tim', $acme))->value(CascadingFeature::class));
    }
}

class CascadingOrganization implements FeatureScopeSerializeable
{
    public function __construct(public string $id)
    {
        //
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

class CascadingUser implements FeatureScopeSerializeable
{
    public function __construct(public string $id, public CascadingOrganization|CascadingTeam|null $organization)
    {
        //
    }

    public function featureScopeSerialize(): string
    {
        return "user|{$this->id}";
    }
}

class CascadingFeature
{
    public static $resolve;

    public static $before;

    public function cascade(mixed $scope): array
    {
        return match (true) {
            $scope instanceof CascadingUser => [new GlobalScope, $scope->organization],
            $scope instanceof CascadingOrganization => [new GlobalScope],
            default => [],
        };
    }

    public function resolve(mixed $scope)
    {
        return (static::$resolve)($scope);
    }

    public function before(mixed $scope)
    {
        return (static::$before)($scope);
    }
}

class CascadingFeatureMostSpecificFirst extends CascadingFeature
{
    public function cascade(mixed $scope): array
    {
        return [$scope, ...array_reverse(parent::cascade($scope))];
    }
}

class CascadingFeatureWithoutCascade
{
    public function resolve(mixed $scope)
    {
        return false;
    }
}

class CascadingUserFeature
{
    public function cascade(CascadingUser $user): array
    {
        return [new GlobalScope];
    }

    public function resolve(mixed $scope)
    {
        return false;
    }
}

class CascadingOrganizationFeature
{
    public function cascade(CascadingUser $user): array
    {
        return [$user->organization];
    }

    public function resolve(CascadingOrganization|CascadingUser $scope)
    {
        return $scope instanceof CascadingOrganization && $scope->id === 'acme';
    }
}
