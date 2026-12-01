<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Restores the official Egyptian governorates and the shared (company_id NULL) starter cities that
 * migration 2026_08_30_000096 seeds, when a database lost them. Insert-if-missing only: existing
 * rows are never updated or deleted, so running it twice is safe. Dry run unless --apply is given.
 */
class RestoreEgyptGeography extends Command
{
    protected $signature = 'geo:restore-egypt
        {--apply : Insert the missing rows; without this flag the command only reports what is missing}';

    protected $description = 'Insert the missing official Egyptian governorates and shared starter cities (never updates or deletes)';

    /** Same data as migration 2026_08_30_000096_add_customer_supplier_data_management. [code, name_ar, name_en] */
    public const GOVERNORATES = [
        ['CAI', 'القاهرة', 'Cairo'], ['GIZ', 'الجيزة', 'Giza'], ['ALX', 'الإسكندرية', 'Alexandria'],
        ['DKH', 'الدقهلية', 'Dakahlia'], ['SHR', 'البحر الأحمر', 'Red Sea'], ['BHR', 'البحيرة', 'Beheira'],
        ['FYM', 'الفيوم', 'Fayoum'], ['GHR', 'الغربية', 'Gharbia'], ['ISL', 'الإسماعيلية', 'Ismailia'],
        ['MNF', 'المنوفية', 'Monufia'], ['MIN', 'المنيا', 'Minya'], ['QLY', 'القليوبية', 'Qalyubia'],
        ['WGD', 'الوادي الجديد', 'New Valley'], ['SUZ', 'السويس', 'Suez'], ['ASW', 'أسوان', 'Aswan'],
        ['ASY', 'أسيوط', 'Assiut'], ['BNS', 'بني سويف', 'Beni Suef'], ['PSD', 'بورسعيد', 'Port Said'],
        ['DMT', 'دمياط', 'Damietta'], ['SHQ', 'الشرقية', 'Sharqia'], ['SIN', 'جنوب سيناء', 'South Sinai'],
        ['KFS', 'كفر الشيخ', 'Kafr El Sheikh'], ['MTR', 'مطروح', 'Matrouh'], ['LXR', 'الأقصر', 'Luxor'],
        ['QNA', 'قنا', 'Qena'], ['NSI', 'شمال سيناء', 'North Sinai'], ['SHG', 'سوهاج', 'Sohag'],
    ];

    /** [governorate code, city code, name_ar, name_en] */
    public const CITIES = [
        ['CAI', 'CAI-CENTRAL', 'وسط القاهرة', 'Central Cairo'], ['CAI', 'CAI-NASR', 'مدينة نصر', 'Nasr City'],
        ['CAI', 'CAI-HELIOPOLIS', 'مصر الجديدة', 'Heliopolis'], ['CAI', 'CAI-MAADI', 'المعادي', 'Maadi'],
        ['CAI', 'CAI-NEW', 'القاهرة الجديدة', 'New Cairo'], ['GIZ', 'GIZ-GIZA', 'الجيزة', 'Giza'],
        ['GIZ', 'GIZ-DOKKI', 'الدقي', 'Dokki'], ['GIZ', 'GIZ-MOHANDESSIN', 'المهندسين', 'Mohandessin'],
        ['GIZ', 'GIZ-OCTOBER', 'السادس من أكتوبر', '6th of October'], ['GIZ', 'GIZ-SHEIKH', 'الشيخ زايد', 'Sheikh Zayed'],
        ['ALX', 'ALX-CENTRAL', 'وسط الإسكندرية', 'Central Alexandria'], ['ALX', 'ALX-MONTAZA', 'المنتزه', 'Montaza'],
        ['ALX', 'ALX-SMOUHA', 'سموحة', 'Smouha'], ['ALX', 'ALX-BORG', 'برج العرب', 'Borg El Arab'],
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'Applying: inserting missing rows only.' : 'Dry run: nothing will be written (use --apply).');
        $this->line(sprintf('Before: governorates=%d, cities=%d', DB::table('governorates')->count(), DB::table('cities')->count()));

        $result = DB::transaction(function () use ($apply): array {
            $now = now();
            $existingCodes = DB::table('governorates')->pluck('code')->map(fn ($code): string => (string) $code)->all();
            $existingNames = DB::table('governorates')->pluck('name_ar')->map(fn ($name): string => trim((string) $name))->all();
            $nextSort = (int) DB::table('governorates')->max('sort_order');
            $missingGovernorates = [];
            foreach (self::GOVERNORATES as $index => [$code, $nameAr, $nameEn]) {
                if (in_array($code, $existingCodes, true) || in_array($nameAr, $existingNames, true)) {
                    continue;
                }
                $missingGovernorates[] = [
                    'code' => $code, 'name_ar' => $nameAr, 'name_en' => $nameEn,
                    'sort_order' => $nextSort > 0 ? ++$nextSort : $index + 1,
                    'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            if ($apply && $missingGovernorates !== []) {
                DB::table('governorates')->insert($missingGovernorates);
            }

            // Cities: company_id NULL never collides in a MySQL unique index, so check explicitly.
            $governorateIds = DB::table('governorates')->pluck('id', 'code');
            $missingCities = [];
            $skippedCities = 0;
            foreach (self::CITIES as $index => [$governorateCode, $code, $nameAr, $nameEn]) {
                $governorateId = $governorateIds[$governorateCode] ?? null;
                if ($governorateId === null) {
                    $skippedCities++; // dry run with a missing governorate, or a governorate kept under another code

                    continue;
                }
                $exists = DB::table('cities')->where('governorate_id', $governorateId)->whereNull('company_id')
                    ->where(fn ($query) => $query->where('code', $code)->orWhere('name_ar_normalized', mb_strtolower(trim($nameAr))))
                    ->exists();
                if ($exists) {
                    continue;
                }
                $missingCities[] = [
                    'governorate_id' => $governorateId, 'company_id' => null, 'code' => $code,
                    'name_ar' => $nameAr, 'name_en' => $nameEn,
                    'name_ar_normalized' => mb_strtolower(trim($nameAr)), 'name_en_normalized' => mb_strtolower(trim($nameEn)),
                    'sort_order' => $index + 1, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            if ($apply && $missingCities !== []) {
                DB::table('cities')->insert($missingCities);
            }

            return [count($missingGovernorates), count($missingCities), $skippedCities];
        });

        [$governorates, $cities, $skipped] = $result;
        $verb = $apply ? 'Inserted' : 'Missing';
        $this->line(sprintf('%s: governorates=%d, cities=%d', $verb, $governorates, $cities));
        if (! $apply && $skipped > 0) {
            $this->line(sprintf('Plus %d starter cities whose governorate is missing (they will be added with it).', $skipped));
        }
        $this->line(sprintf('After: governorates=%d, cities=%d', DB::table('governorates')->count(), DB::table('cities')->count()));

        return self::SUCCESS;
    }
}
