<?php

namespace Tests\Feature;

use App\Models\User;
use App\Repositories\CatalogRepository;
use App\Repositories\IllOfferingRepository;
use App\Repositories\LeasedlineCatalogRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IntegrationCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'services.integration.test_users' => ['test-operator', 'another-test-operator'],
            'database.connections.catalog' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);
        DB::purge('catalog');
    }

    public function test_alternating_users_read_only_their_groups_cached_catalogs(): void
    {
        foreach (['' => 'live', ':test' => 'test'] as $suffix => $name) {
            Cache::put('catalog.base_data'.$suffix, [['Id' => 1, 'Name' => $name]], 43200);
            Cache::put('catalog.student_numbers'.$suffix, [$name], 43200);
            foreach (['ill.offerings', 'ill.normal.offerings', 'fwa.postpaid.offerings.4G ILL', 'fwa.postpaid.offerings.5G ILL'] as $key) {
                Cache::put($key.$suffix, [['name' => $name]], 43200);
            }
        }
        $mobile = app(CatalogRepository::class);
        $legacy = app(IllOfferingRepository::class);
        $leasedline = app(LeasedlineCatalogRepository::class);

        foreach (['live-operator' => 'live', 'test-operator' => 'test', 'another-test-operator' => 'test', 'another-live-operator' => 'live'] as $username => $name) {
            $this->actingAs(User::factory()->make(['name' => $username]));

            $this->assertSame($name, $mobile->findOfferingById(1)['Name']);
            $this->assertTrue($mobile->isStudentPostpaidNumber($name));
            $this->assertFalse($mobile->isStudentPostpaidNumber($name === 'live' ? 'test' : 'live'));
            $this->assertSame([['name' => $name]], $legacy->getOfferings()->all());
            $this->assertSame([['name' => $name]], $leasedline->getNormalOfferings()->all());
            $this->assertSame([['name' => $name]], $leasedline->getPostpaidFwaOfferings('4G ILL')->all());
            $this->assertSame([['name' => $name]], $leasedline->getPostpaidFwaOfferings('5G ILL')->all());
        }
    }

    public static function environments(): array
    {
        return [
            'live' => ['live-operator', '', ':test'],
            'test' => ['test-operator', ':test', ''],
        ];
    }

    #[DataProvider('environments')]
    public function test_refresh_and_clear_leave_the_other_groups_cache_untouched(string $username, string $suffix, string $otherSuffix): void
    {
        $this->actingAs(User::factory()->make(['name' => $username]));
        $connection = DB::connection('catalog');
        $connection->statement('CREATE TABLE offerings (Id INTEGER, Name TEXT, AddOn TEXT, CategoryId INTEGER, ShortName TEXT, Price INTEGER, DataBucket TEXT, Validity TEXT, SubscriptionType INTEGER, Type INTEGER, IsStudentPlan INTEGER, Only4G INTEGER, ForPO INTEGER, NotForPO INTEGER, NotFor5G INTEGER)');
        $connection->statement('CREATE TABLE offeringcategory (Id INTEGER, Name TEXT, DisplayOrder INTEGER)');
        $connection->statement('CREATE TABLE student_numbers (MSISDN TEXT)');
        $connection->statement('CREATE TABLE leasedlineofferings (Id INTEGER, Name TEXT, sim_type TEXT, base_plan TEXT, is_booster INTEGER, status TEXT)');
        $connection->statement('CREATE TABLE leasedlineofferingsdtls (leasedline_id INTEGER, price INTEGER, data_cap TEXT, max_speed TEXT, default_speed TEXT)');
        $connection->table('offerings')->insert(['Id' => 1, 'Name' => 'Fresh mobile']);
        $connection->table('student_numbers')->insert(['MSISDN' => '12345678']);
        $connection->table('leasedlineofferings')->insert(['Id' => 2, 'Name' => 'Fresh ILL']);
        foreach (['catalog.base_data', 'catalog.student_numbers', 'ill.offerings'] as $key) {
            Cache::put($key.$suffix, ['stale'], 43200);
            Cache::put($key.$otherSuffix, ['other group'], 43200);
        }

        $mobile = app(CatalogRepository::class);
        $legacy = app(IllOfferingRepository::class);
        $this->assertSame(['plans_cached' => 1, 'student_numbers_cached' => 1], $mobile->refreshCatalogCache());
        $this->assertSame(['offerings_cached' => 1], $legacy->refreshCache());
        $this->assertSame('Fresh mobile', $mobile->findOfferingById(1)['Name']);
        $this->assertTrue($mobile->isStudentPostpaidNumber('12345678'));
        $this->assertSame('Fresh ILL', $legacy->getOfferings()->first()['Name']);

        $legacy->clearCache();

        $this->assertFalse(Cache::has('ill.offerings'.$suffix));
        foreach (['catalog.base_data', 'catalog.student_numbers', 'ill.offerings'] as $key) {
            $this->assertSame(['other group'], Cache::get($key.$otherSuffix));
        }
    }

    public function test_test_catalog_misses_populate_only_test_keys_and_expire_after_twelve_hours(): void
    {
        $this->freezeTime();
        $this->actingAs(User::factory()->make(['name' => 'test-operator']));
        DB::connection('catalog')->statement('CREATE TABLE student_numbers (MSISDN TEXT)');
        DB::connection('catalog')->table('student_numbers')->insert(['MSISDN' => '12345678']);
        $repository = app(CatalogRepository::class);

        $this->assertTrue($repository->isStudentPostpaidNumber('12345678'));
        $this->assertSame(['12345678'], Cache::get('catalog.student_numbers:test'));
        $this->assertFalse(Cache::has('catalog.student_numbers'));
        DB::connection('catalog')->table('student_numbers')->delete();
        $this->travel(43199)->seconds();
        $this->assertTrue($repository->isStudentPostpaidNumber('12345678'));
        $this->travel(2)->seconds();
        $this->assertFalse($repository->isStudentPostpaidNumber('12345678'));
    }
}
