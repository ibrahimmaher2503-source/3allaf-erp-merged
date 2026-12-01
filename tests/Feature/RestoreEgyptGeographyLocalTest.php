<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\RestoreEgyptGeography;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

/**
 * geo:restore-egypt against the local MariaDB database inside a rolled-back transaction:
 * removes the unreferenced official rows, restores them, and checks a second run inserts nothing.
 */
final class RestoreEgyptGeographyLocalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $app = require dirname(__DIR__, 2).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        restore_exception_handler();
        restore_error_handler();
        parent::tearDown();
    }

    public function test_it_restores_missing_rows_without_touching_existing_ones(): void
    {
        $codes = array_column(RestoreEgyptGeography::GOVERNORATES, 0);
        $usedGovernorates = DB::table('customers')->whereNotNull('governorate_id')->pluck('governorate_id')->all();
        $usedCities = DB::table('customers')->whereNotNull('city_id')->pluck('city_id')->all();
        DB::table('cities')->whereNull('company_id')->whereNotIn('id', $usedCities)->whereIn('code', array_column(RestoreEgyptGeography::CITIES, 1))->delete();
        $removable = DB::table('governorates')->whereIn('code', $codes)->whereNotIn('id', $usedGovernorates)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('cities')->whereColumn('cities.governorate_id', 'governorates.id'))->pluck('id');
        DB::table('governorates')->whereIn('id', $removable)->delete();
        $kept = DB::table('governorates')->get()->keyBy('id');

        self::assertSame(0, Artisan::call('geo:restore-egypt'));
        self::assertSame($kept->count(), DB::table('governorates')->count(), 'A dry run writes nothing.');

        self::assertSame(0, Artisan::call('geo:restore-egypt', ['--apply' => true]));
        self::assertSame(count($codes), DB::table('governorates')->whereIn('code', $codes)->count());
        foreach (RestoreEgyptGeography::CITIES as [$governorateCode, $code]) {
            $governorateId = DB::table('governorates')->where('code', $governorateCode)->value('id');
            self::assertTrue(DB::table('cities')->where('governorate_id', $governorateId)->whereNull('company_id')->where('code', $code)->exists(), $code);
        }
        foreach ($kept as $id => $row) {
            self::assertEquals($row, DB::table('governorates')->find($id), 'Existing rows are not changed.');
        }

        $governorates = DB::table('governorates')->count();
        $cities = DB::table('cities')->count();
        Artisan::call('geo:restore-egypt', ['--apply' => true]);
        self::assertStringContainsString('Inserted: governorates=0, cities=0', Artisan::output());
        self::assertSame([$governorates, $cities], [DB::table('governorates')->count(), DB::table('cities')->count()]);
    }
}
