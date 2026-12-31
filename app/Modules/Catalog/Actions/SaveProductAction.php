<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Exceptions\ImmutableItemCodeChangeException;
use App\Modules\Catalog\Exceptions\StaleCatalogRecordException;
use App\Modules\Catalog\Models\AgeLabel;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Character;
use App\Modules\Catalog\Models\Colour;
use App\Modules\Catalog\Models\Gender;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductOptionValue;
use App\Modules\Catalog\Models\ProductUnit;
use App\Modules\Catalog\Models\Supplier;
use App\Modules\Catalog\Models\Unit;
use App\Modules\Catalog\Support\ProductPricingContract;
use App\Modules\Platform\Actions\RecordAuditEvent;
use App\Modules\Platform\Models\TaxSetting;
use App\Modules\Platform\Support\AuthorizedCompanyContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class SaveProductAction
{
    /** @var array<int, string> */
    private const PRODUCT_TYPES = ['standard', 'composite', 'service', 'digital'];

    /** @var array<int, string> */
    private const FEED_KINDS = ['feed', 'raw_material', 'additive'];

    private const ANIMAL_TYPES = ['cattle', 'poultry', 'rabbit', 'other'];

    /** @param array<string, mixed> $data */
    public function execute(array $data, ?int $id = null, ?int $expectedVersion = null): Product
    {
        Gate::authorize($id ? 'products_categories_brands.edit' : 'products_categories_brands.create');

        try {
            return DB::transaction(function () use ($data, $id, $expectedVersion): Product {
                $saveAsDraft = (bool) ($data['_save_as_draft'] ?? false);
                $suppliedItemCode = strtoupper(trim((string) ($data['item_code'] ?? '')));
                $itemCode = $suppliedItemCode === '' ? null : $suppliedItemCode;
                $nameAr = trim((string) ($data['name_ar'] ?? ''));
                $nameEn = trim((string) ($data['name_en'] ?? ''));
                $productType = trim((string) ($data['product_type'] ?? 'standard'));
                $status = $saveAsDraft ? 'inactive' : trim((string) ($data['status'] ?? 'active'));
                $feedKind = $this->nullableString($data['feed_kind'] ?? null);
                $animalType = $this->nullableString($data['animal_type'] ?? null);

                if ($nameAr === '') {
                    throw new InvalidArgumentException(__('The Arabic product name is required for the product card.'));
                }

                if (! in_array($productType, self::PRODUCT_TYPES, true)) {
                    throw new InvalidArgumentException(__('The selected product type is not supported.'));
                }

                if (! in_array($status, ['active', 'inactive'], true)) {
                    throw new InvalidArgumentException(__('The selected product status is not supported.'));
                }

                if ($feedKind !== null && ! in_array($feedKind, self::FEED_KINDS, true)) {
                    throw new InvalidArgumentException(__('The selected feed kind is not supported.'));
                }
                if ($animalType !== null && ! in_array($animalType, self::ANIMAL_TYPES, true)) {
                    throw new InvalidArgumentException(__('The selected animal type is not supported.'));
                }

                $category = Category::query()->whereKey((int) ($data['category_id'] ?? 0))->first();
                $brand = ! empty($data['brand_id']) ? Brand::query()->find((int) $data['brand_id']) : null;

                if ($category === null || $category->status !== 'active') {
                    throw new InvalidArgumentException(__('The selected category must exist and be active.'));
                }

                if (! empty($data['brand_id']) && ($brand === null || $brand->status !== 'active')) {
                    throw new InvalidArgumentException(__('The selected brand must exist and be active.'));
                }

                $actor = Auth::user() ?? throw new InvalidArgumentException(__('An authenticated user is required.'));
                $company = app(AuthorizedCompanyContext::class)->resolve($actor, request()->input('company_id'));
                $taxSettingId = ! empty($data['tax_setting_id']) ? (int) $data['tax_setting_id'] : null;
                if ($taxSettingId !== null) {
                    $taxSetting = TaxSetting::query()
                        ->whereKey($taxSettingId)
                        ->where('company_id', $company->id)
                        ->where('status', 'active')
                        ->where(fn ($query) => $query->whereNull('effective_from')->orWhere('effective_from', '<=', now()))
                        ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', now()))
                        ->first();

                    if ($taxSetting === null) {
                        throw new InvalidArgumentException(__('The selected product tax must be active and valid for the current company.'));
                    }
                }

                $supplierId = (int) ($data['preferred_supplier_id'] ?? 0);
                $hasSupplierLinks = array_key_exists('supplier_links', $data);
                $normalizedSupplierLinks = [];
                if ($hasSupplierLinks) {
                    $normalizedSupplierLinks = $this->normalizeSupplierLinks((array) $data['supplier_links']);
                }
                $preferredRow = collect($normalizedSupplierLinks)->firstWhere('is_preferred', true);
                $effectiveSupplierId = $supplierId;
                if ($hasSupplierLinks) {
                    $effectiveSupplierId = $preferredRow !== null
                        ? (int) $preferredRow['supplier_id']
                        : ($supplierId > 0 ? $supplierId : (int) ($normalizedSupplierLinks[0]['supplier_id'] ?? 0));
                }

                $product = $id === null ? null : Product::query()->lockForUpdate()->findOrFail($id);
                $existingSupplierIds = $product === null ? [] : $product->productSuppliers()->pluck('supplier_id')->map(fn ($value): int => (int) $value)->all();

                $supplier = $supplierId > 0
                    ? Supplier::query()->whereKey($supplierId)->where(fn ($query) => $query->where('status', 'active')->orWhereIn('id', $existingSupplierIds))->first()
                    : ($effectiveSupplierId > 0 ? Supplier::query()->whereKey($effectiveSupplierId)->where(fn ($query) => $query->where('status', 'active')->orWhereIn('id', $existingSupplierIds))->first() : null);
                if ($supplierId > 0 && $supplier === null) {
                    throw new InvalidArgumentException(__('The selected supplier must exist and be active.'));
                }

                if ($hasSupplierLinks) {
                    $requestedSupplierIds = array_column($normalizedSupplierLinks, 'supplier_id');
                    $newSupplierIds = array_values(array_diff($requestedSupplierIds, $existingSupplierIds));
                    if ($newSupplierIds !== []) {
                        $activeCount = Supplier::query()->whereIn('id', $newSupplierIds)->where('status', 'active')->count();
                        if ($activeCount !== count($newSupplierIds)) {
                            throw new InvalidArgumentException(__('Each newly linked supplier must exist and be active.'));
                        }
                    }
                    if ($requestedSupplierIds !== []) {
                        $foundCount = Supplier::query()->whereIn('id', $requestedSupplierIds)->count();
                        if ($foundCount !== count($requestedSupplierIds)) {
                            throw new InvalidArgumentException(__('One or more selected suppliers could not be found.'));
                        }
                    }
                }

                if ($product?->isVariant()) {
                    throw new InvalidArgumentException(__('Variation descriptive fields are owned by the family. Open the family variation matrix to manage this SKU.'));
                }

                if ($product !== null && $product->item_code !== null && $suppliedItemCode !== '' && $product->item_code !== $suppliedItemCode) {
                    throw new ImmutableItemCodeChangeException(__('The internal item code is immutable after product creation.'));
                }

                if ($product !== null && $expectedVersion !== null && $product->lock_version !== $expectedVersion) {
                    throw new StaleCatalogRecordException(__('This product changed in another session. Reload it before saving.'));
                }

                // Blank or omitted cost on edit retains the locked saved value.
                // A caller without cost access cannot supply a replacement cost.
                $pricingData = $data;
                if (! $actor->hasPermission('products_categories_brands.cost_view') || blank($data['average_cost'] ?? null)) {
                    $pricingData['average_cost'] = $product?->average_cost;
                    unset($data['average_cost']);
                }
                $pricing = $saveAsDraft
                    ? $this->draftPricing($pricingData)
                    : app(ProductPricingContract::class)->forProductCard($pricingData['average_cost'] ?? null, $pricingData['sale_price'] ?? null);

                if ($product !== null && ! array_key_exists('product_type', $data)) {
                    $productType = $product->product_type;
                }

                if ($product?->item_code !== null) {
                    $itemCode = $product->item_code;
                }

                $identity = null;
                if ($itemCode !== null && $product === null) {
                    $identity = app(ReserveProductIdentityAction::class)->reserve($itemCode, $effectiveSupplierId ?: null);
                    $itemCode = $identity['item_code'];
                } elseif ($itemCode === null && ! $saveAsDraft) {
                    $identity = app(ReserveProductIdentityAction::class)->reserve(null, $effectiveSupplierId ?: null);
                    $itemCode = $identity['item_code'];
                }

                $attributes = [
                    'item_code' => $itemCode,
                    'name_ar' => $nameAr,
                    'name_en' => $nameEn,
                    'description_ar' => $this->nullableString($data['description_ar'] ?? null),
                    'description_en' => $this->nullableString($data['description_en'] ?? null),
                    'short_description_ar' => $this->nullableString($data['short_description_ar'] ?? null), 'short_description_en' => $this->nullableString($data['short_description_en'] ?? null),
                    'full_description_ar' => $this->nullableString($data['full_description_ar'] ?? null), 'full_description_en' => $this->nullableString($data['full_description_en'] ?? null),
                    'meta_title_ar' => $this->nullableString($data['meta_title_ar'] ?? null), 'meta_title_en' => $this->nullableString($data['meta_title_en'] ?? null), 'meta_description_ar' => $this->nullableString($data['meta_description_ar'] ?? null), 'meta_description_en' => $this->nullableString($data['meta_description_en'] ?? null),
                    'seo_slug' => $this->nullableSlug($data['seo_slug'] ?? null, $id), 'publish_visibility' => $this->nullableString($data['publish_visibility'] ?? null), 'sort_order' => ($data['sort_order'] ?? null) === null || ($data['sort_order'] ?? '') === '' ? null : max(0, (int) $data['sort_order']),
                    'model_number' => array_key_exists('model_number', $data) ? $this->nullableString($data['model_number']) : $product?->model_number,
                    'product_type' => $productType,
                    'feed_kind' => $feedKind,
                    'animal_type' => $animalType,
                    'protein_percentage' => $this->nullablePercentage($data['protein_percentage'] ?? null),
                    'track_batches' => (bool) ($data['track_batches'] ?? false),
                    'track_expiry' => (bool) ($data['track_expiry'] ?? false),
                    'unit_of_measure' => $this->nullableString($data['unit_of_measure'] ?? null),
                    'category_id' => (int) $data['category_id'],
                    'brand_id' => ! empty($data['brand_id']) ? (int) $data['brand_id'] : null,
                    'tax_setting_id' => $taxSettingId,
                    'originating_supplier_id' => $product?->originating_supplier_id ?? ($effectiveSupplierId > 0 ? $effectiveSupplierId : null),
                    'barcode_registration_type' => $this->nullableString($data['barcode_registration_type'] ?? null),
                    'status' => $status,
                    'reorder_threshold' => in_array($productType, ['service', 'digital'], true) ? null : $this->nullableNumeric($data['reorder_threshold'] ?? null),
                    'dimension_length' => $this->nullableNumeric($data['dimension_length'] ?? null),
                    'dimension_width' => $this->nullableNumeric($data['dimension_width'] ?? null),
                    'dimension_height' => $this->nullableNumeric($data['dimension_height'] ?? null),
                    'dimension_unit' => $this->nullableString($data['dimension_unit'] ?? null),
                    'weight' => $this->nullableNumeric($data['weight'] ?? null),
                    'weight_unit' => $this->nullableString($data['weight_unit'] ?? null),
                    'target_age' => $this->nullableString($data['target_age'] ?? null),
                    'age_label_id' => $this->nullableLookupId($data['age_label_id'] ?? null, AgeLabel::class),
                    'suitable_gender' => $this->nullableString($data['suitable_gender'] ?? null),
                    'gender_id' => $this->nullableLookupId($data['gender_id'] ?? null, Gender::class),
                    'colour' => $this->nullableString($data['colour'] ?? null),
                    'colour_id' => $this->nullableLookupId($data['colour_id'] ?? null, Colour::class),
                    'size' => $this->nullableString($data['size'] ?? null),
                    'character' => $this->nullableString($data['character'] ?? null),
                    'character_id' => $this->nullableLookupId($data['character_id'] ?? null, Character::class),
                    'key_points_ar' => $this->nullableString($data['key_points_ar'] ?? null),
                    'key_points_en' => $this->nullableString($data['key_points_en'] ?? null),
                    'keywords_ar' => $this->nullableString($data['keywords_ar'] ?? null),
                    'keywords_en' => $this->nullableString($data['keywords_en'] ?? null),
                    'fractional_quantity' => array_key_exists('fractional_quantity', $data)
                        ? filter_var($data['fractional_quantity'], FILTER_VALIDATE_BOOLEAN)
                        : true,
                    'sale_price' => $pricing['sale_price'],
                    'open_price' => (bool) ($data['open_price'] ?? false),
                    'sell_online' => (bool) ($data['sell_online'] ?? false),
                    'battery_required' => (bool) ($data['battery_required'] ?? false),
                    'battery_details' => $this->nullableString($data['battery_details'] ?? null),
                ];

                // DEC-038 has no catalog cost-field grant. Keep the field available in the
                // contract for later approved work, but never accept a normal forged mutation.
                if ($product === null) {
                    $attributes['average_cost'] = auth()->user()?->hasPermission('products_categories_brands.cost_view')
                        ? $pricing['average_cost']
                        : null;
                } elseif (auth()->user()?->hasPermission('products_categories_brands.cost_view')) {
                    $attributes['average_cost'] = $pricing['average_cost'];
                }

                if ($product !== null) {
                    foreach ([
                        'description_ar', 'description_en', 'short_description_ar', 'short_description_en', 'full_description_ar', 'full_description_en', 'meta_title_ar', 'meta_title_en', 'meta_description_ar', 'meta_description_en', 'seo_slug', 'publish_visibility', 'sort_order', 'model_number', 'feed_kind', 'animal_type', 'protein_percentage', 'track_batches', 'track_expiry', 'unit_of_measure', 'average_cost', 'sale_price', 'battery_required', 'battery_details', 'tax_setting_id',
                        'reorder_threshold', 'dimension_length', 'dimension_width', 'dimension_height',
                        'dimension_unit', 'weight', 'weight_unit', 'open_price', 'sell_online', 'target_age', 'age_label_id', 'suitable_gender', 'gender_id', 'colour', 'colour_id', 'size', 'character', 'character_id',
                        'key_points_ar', 'key_points_en', 'keywords_ar', 'keywords_en', 'fractional_quantity',
                    ] as $optionalField) {
                        if (! array_key_exists($optionalField, $data)) {
                            unset($attributes[$optionalField]);
                        }
                    }
                    if ($product !== null && ! array_key_exists('preferred_supplier_id', $data) && ! $hasSupplierLinks) {
                        unset($attributes['originating_supplier_id']);
                    }
                }

                if ($product === null) {
                    $attributes['barcode_mode'] = 'none';
                    $attributes['lock_version'] = 0;
                    $product = Product::query()->create($attributes);
                    $event = 'create_product_card';
                    $before = null;
                } else {
                    $before = $this->auditValues($product);
                    $previousType = $product->product_type;
                    $product->update([
                        ...$attributes,
                        'lock_version' => $product->lock_version + 1,
                    ]);
                    $event = $previousType !== $productType ? 'change_product_type' : 'update_product_card';

                    if ($product->has_variations) {
                        $this->syncFamilyDescriptions($product);
                    }
                }

                if ($identity !== null) {
                    app(ReserveProductIdentityAction::class)->createPrimaryBarcode($product, $identity['item_code'], $identity['barcode_source']);
                    $product->update(['barcode_mode' => $identity['barcode_source']]);
                }

                foreach ([['age_label_ids', 'ages'], ['character_ids', 'characters'], ['colour_ids', 'colours'], ['gender_ids', 'genders']] as [$input, $relation]) {
                    if (array_key_exists($input, $data)) {
                        $product->{$relation}()->sync(array_values(array_filter(array_map('intval', (array) $data[$input]))));
                    }
                }
                if (array_key_exists('filter_value_ids', $data)) {
                    $this->syncFilters($product, $data['filter_value_ids']);
                }
                if ($hasSupplierLinks) {
                    $this->syncProductSuppliers($product, $normalizedSupplierLinks, (int) $actor->id);
                } elseif (array_key_exists('preferred_supplier_id', $data)) {
                    $previousPreferred = $product->productSuppliers()
                        ->where('is_preferred', true)
                        ->lockForUpdate()
                        ->get();
                    foreach ($previousPreferred as $previousRelation) {
                        $previousBefore = $previousRelation->only(['product_id', 'supplier_id', 'supplier_item_code', 'is_preferred', 'notes']);
                        $previousRelation->update(['is_preferred' => false]);
                        app(RecordAuditEvent::class)->execute(
                            category: 'master_data',
                            event: 'change_product_supplier_preference',
                            source: $previousRelation,
                            before: $previousBefore,
                            after: $previousRelation->fresh()->only(['product_id', 'supplier_id', 'supplier_item_code', 'is_preferred', 'notes']),
                            metadata: ['source' => 'product_card'],
                        );
                    }

                    if ($supplier !== null) {
                        $relation = $product->productSuppliers()->firstOrNew(['supplier_id' => $supplier->id]);
                        $beforeRelation = $relation->exists
                            ? $relation->only(['product_id', 'supplier_id', 'supplier_item_code', 'is_preferred', 'notes'])
                            : null;
                        $relation->fill([
                            'is_preferred' => true,
                            'supplier_item_code' => $this->nullableString($data['supplier_item_code'] ?? null) ?? $relation->supplier_item_code,
                        ])->save();
                        app(RecordAuditEvent::class)->execute(
                            category: 'master_data',
                            event: 'change_product_supplier_preference',
                            source: $relation,
                            before: $beforeRelation,
                            after: $relation->fresh()->only(['product_id', 'supplier_id', 'supplier_item_code', 'is_preferred', 'notes']),
                            metadata: ['source' => 'product_card'],
                        );
                    }
                }

                if (array_key_exists('product_units', $data)) {
                    $this->syncProductUnits($product, (array) $data['product_units']);
                }

                app(RecordAuditEvent::class)->execute(
                    category: 'master_data',
                    event: $event,
                    source: $product,
                    before: $before,
                    after: $this->auditValues($product->fresh()),
                );

                return $product->fresh();
            }, attempts: 3);
        } catch (ImmutableItemCodeChangeException $exception) {
            $product = $id === null ? null : Product::query()->find($id);

            if ($product !== null) {
                app(RecordAuditEvent::class)->execute(
                    category: 'master_data',
                    event: 'attempted_immutable_item_code_change',
                    source: $product,
                    before: ['item_code' => $product->item_code],
                    after: ['item_code' => strtoupper(trim((string) ($data['item_code'] ?? '')))],
                    metadata: ['outcome' => 'denied'],
                );
            }

            throw $exception;
        }
    }

    public function toggleStatus(int $id): Product
    {
        Gate::authorize('products_categories_brands.edit');

        return DB::transaction(function () use ($id): Product {
            $product = Product::query()->lockForUpdate()->findOrFail($id);
            if ($product->status !== 'active' && $product->hasIncompleteCard()) {
                throw new InvalidArgumentException(__('Complete the required product card fields and allocate its final code before activation.'));
            }
            $before = ['status' => $product->status, 'lock_version' => $product->lock_version];
            $product->update([
                'status' => $product->status === 'active' ? 'inactive' : 'active',
                'lock_version' => $product->lock_version + 1,
            ]);

            app(RecordAuditEvent::class)->execute(
                category: 'master_data',
                event: 'toggle_product_status',
                source: $product,
                before: $before,
                after: ['status' => $product->status, 'lock_version' => $product->lock_version],
            );

            return $product->fresh();
        });
    }

    /** @return array<string, mixed> */
    private function auditValues(Product $product): array
    {
        return $product->only([
            'item_code', 'name_ar', 'name_en', 'description_ar', 'description_en', 'model_number',
            'product_type', 'feed_kind', 'animal_type', 'protein_percentage', 'track_batches', 'track_expiry', 'unit_of_measure', 'category_id', 'brand_id', 'tax_setting_id', 'status', 'barcode_mode',
            'average_cost', 'reorder_threshold', 'dimension_length', 'dimension_width', 'dimension_height',
            'dimension_unit', 'weight', 'target_age', 'suitable_gender', 'colour', 'size', 'character',
            'key_points_ar', 'key_points_en', 'keywords_ar', 'keywords_en', 'fractional_quantity',
            'lock_version',
        ]);
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    private function nullableSlug(mixed $value, ?int $id): ?string
    {
        $slug = trim((string) ($value ?? ''));
        if ($slug === '') {
            return null;
        } $query = Product::query()->where('seo_slug', $slug);
        if ($id !== null) {
            $query->where('id', '<>', $id);
        } if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) || $query->exists()) {
            throw new InvalidArgumentException(__('The SEO slug must be lowercase, URL-safe, and unique.'));
        }

        return $slug;
    }

    private function nullableNumeric(mixed $value): float|int|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || (float) $value < 0) {
            throw new InvalidArgumentException(__('Numeric product values must be zero or greater.'));
        }

        return (float) $value;
    }

    private function nullablePercentage(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
            throw new InvalidArgumentException(__('Protein percentage must be between zero and one hundred.'));
        }

        return bcadd((string) $value, '0', 2);
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return list<array{supplier_id: int, supplier_item_code: ?string, is_preferred: bool, notes: ?string}>
     */
    private function normalizeSupplierLinks(array $rows): array
    {
        $normalized = [];
        $seenSupplierIds = [];
        $preferredCount = 0;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $rawSupplierId = $row['supplier_id'] ?? null;
            if (blank($rawSupplierId)) {
                continue;
            }
            $supplierId = (int) $rawSupplierId;
            if ($supplierId < 1) {
                continue;
            }
            if (isset($seenSupplierIds[$supplierId])) {
                throw new InvalidArgumentException(__('Each supplier can only be linked once to the same product.'));
            }
            $seenSupplierIds[$supplierId] = true;
            $isPreferred = filter_var($row['is_preferred'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($isPreferred) {
                $preferredCount++;
                if ($preferredCount > 1) {
                    throw new InvalidArgumentException(__('Only one supplier can be marked as preferred for a product.'));
                }
            }

            $normalized[] = [
                'supplier_id' => $supplierId,
                'supplier_item_code' => $this->nullableString($row['supplier_item_code'] ?? null),
                'is_preferred' => $isPreferred,
                'notes' => $this->nullableString($row['notes'] ?? null),
            ];
        }

        return $normalized;
    }

    /** @param list<array{supplier_id: int, supplier_item_code: ?string, is_preferred: bool, notes: ?string}> $rows */
    private function syncProductSuppliers(Product $product, array $rows, int $actorId): void
    {
        $existing = $product->productSuppliers()->lockForUpdate()->get()->keyBy('supplier_id');
        $submittedBySupplier = collect($rows)->keyBy('supplier_id');

        foreach ($existing as $existingSupplierId => $relation) {
            $submitted = $submittedBySupplier->get($existingSupplierId);
            if ($relation->is_preferred && ($submitted === null || ! $submitted['is_preferred'])) {
                $before = $relation->only(['product_id', 'supplier_id', 'supplier_item_code', 'is_preferred', 'notes']);
                $relation->update(['is_preferred' => false, 'updated_by' => $actorId]);
                app(RecordAuditEvent::class)->execute(
                    category: 'master_data',
                    event: 'change_product_supplier_preference',
                    source: $relation,
                    before: $before,
                    after: $relation->fresh()->only(['product_id', 'supplier_id', 'supplier_item_code', 'is_preferred', 'notes']),
                    metadata: ['source' => 'product_card'],
                );
            }
        }

        foreach ($rows as $row) {
            $relation = $existing->get($row['supplier_id']);
            if ($relation === null) {
                $created = $product->productSuppliers()->create([
                    'supplier_id' => $row['supplier_id'],
                    'supplier_item_code' => $row['supplier_item_code'],
                    'is_preferred' => $row['is_preferred'],
                    'notes' => $row['notes'],
                    'created_by' => $actorId,
                    'updated_by' => $actorId,
                ]);
                app(RecordAuditEvent::class)->execute(
                    category: 'master_data',
                    event: $row['is_preferred'] ? 'change_product_supplier_preference' : 'create_product_supplier',
                    source: $created,
                    before: null,
                    after: $created->only(['product_id', 'supplier_id', 'supplier_item_code', 'is_preferred', 'notes']),
                    metadata: ['source' => 'product_card'],
                );

                continue;
            }

            $before = $relation->only(['product_id', 'supplier_id', 'supplier_item_code', 'is_preferred', 'notes']);
            $changed = $before['supplier_item_code'] !== $row['supplier_item_code']
                || (bool) $before['is_preferred'] !== $row['is_preferred']
                || $before['notes'] !== $row['notes'];

            if ($changed) {
                $relation->update([
                    'supplier_item_code' => $row['supplier_item_code'],
                    'is_preferred' => $row['is_preferred'],
                    'notes' => $row['notes'],
                    'updated_by' => $actorId,
                ]);
                app(RecordAuditEvent::class)->execute(
                    category: 'master_data',
                    event: (bool) $before['is_preferred'] !== $row['is_preferred'] ? 'change_product_supplier_preference' : 'update_product_supplier',
                    source: $relation,
                    before: $before,
                    after: $relation->fresh()->only(['product_id', 'supplier_id', 'supplier_item_code', 'is_preferred', 'notes']),
                    metadata: ['source' => 'product_card'],
                );
            }
        }

        foreach ($existing as $existingSupplierId => $relation) {
            if (! $submittedBySupplier->has($existingSupplierId)) {
                $before = $relation->only(['product_id', 'supplier_id', 'supplier_item_code', 'is_preferred', 'notes', 'last_purchase_price', 'last_purchase_date']);
                app(RecordAuditEvent::class)->execute(
                    category: 'master_data',
                    event: 'delete_product_supplier',
                    source: $relation,
                    before: $before,
                    after: null,
                    metadata: ['source' => 'product_card'],
                );
                $relation->delete();
            }
        }
    }

    /** @param array<int, mixed> $rows */
    private function syncProductUnits(Product $product, array $rows): void
    {
        if ($rows === []) {
            throw new InvalidArgumentException(__('Add at least one product unit.'));
        }

        $unitIds = [];
        $baseCount = 0;

        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new InvalidArgumentException(__('Product unit data is invalid.'));
            }

            $unitId = filter_var($row['unit_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $factor = trim((string) ($row['conversion_factor'] ?? ''));
            $isBase = filter_var($row['is_base_unit'] ?? false, FILTER_VALIDATE_BOOLEAN);

            if ($unitId === false || in_array($unitId, $unitIds, true) || ! is_numeric($factor) || ! preg_match('/^(?:0*[1-9]\d*)(?:\.\d{1,6})?$|^0\.0*[1-9]\d{0,5}$/', $factor)) {
                throw new InvalidArgumentException(__('Each product unit must be unique and have a positive conversion factor.'));
            }

            if (! Unit::query()->whereKey($unitId)->where('status', 'active')->lockForUpdate()->exists()) {
                throw new InvalidArgumentException(__('The selected product unit is not active.'));
            }

            if ($isBase && bccomp($factor, '1', 6) !== 0) {
                throw new InvalidArgumentException(__('The base product unit conversion factor must equal one.'));
            }

            $unitIds[] = $unitId;
            $baseCount += $isBase ? 1 : 0;
            ProductUnit::query()->updateOrCreate(
                ['product_id' => $product->id, 'unit_id' => $unitId],
                [
                    'conversion_factor' => bcadd($factor, '0', 6),
                    'is_base_unit' => $isBase,
                    'is_purchase_unit' => filter_var($row['is_purchase_unit'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'is_sale_unit' => filter_var($row['is_sale_unit'] ?? false, FILTER_VALIDATE_BOOLEAN),
                ],
            );
        }

        if ($baseCount !== 1) {
            throw new InvalidArgumentException(__('Select exactly one base product unit.'));
        }

        $removedProductUnitIds = ProductUnit::query()
            ->where('product_id', $product->id)
            ->whereNotIn('unit_id', $unitIds)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        if ($removedProductUnitIds !== []) {
            if (DB::table('sale_lines')->whereIn('product_unit_id', $removedProductUnitIds)->exists()) {
                throw new InvalidArgumentException(__('A unit you removed or replaced is used in past sales. To save your price changes, restore that unit in the Product units section and save again.'));
            }

            foreach (['product_price_overrides', 'customer_product_prices', 'scale_product_mappings', 'purchase_order_lines', 'purchase_invoice_lines'] as $referencingTable) {
                if (DB::table($referencingTable)->whereIn('product_unit_id', $removedProductUnitIds)->exists()) {
                    throw new InvalidArgumentException(__('A unit you removed or replaced is used in existing pricing rules, scale mappings, or transactions. To save your changes, restore that unit in the Product units section and save again.'));
                }
            }

            ProductUnit::query()->whereIn('id', $removedProductUnitIds)->delete();
        }
        $baseUnit = Unit::query()->findOrFail($unitIds[array_search(true, array_map(
            fn (array $row): bool => filter_var($row['is_base_unit'] ?? false, FILTER_VALIDATE_BOOLEAN),
            $rows,
        ), true)]);
        $product->update(['unit_of_measure' => $baseUnit->code, 'fractional_quantity' => $product->fractional_quantity || $baseUnit->decimal_places > 0]);
    }

    /** @param array<string, mixed> $data
     * @return array{average_cost: string|null, sale_price: string|null}
     */
    private function draftPricing(array $data): array
    {
        $averageCost = $data['average_cost'] ?? null;
        $salePrice = $data['sale_price'] ?? null;

        if (($averageCost === null || $averageCost === '') && ($salePrice === null || $salePrice === '')) {
            return ['average_cost' => null, 'sale_price' => null];
        }

        return [
            'average_cost' => app(ProductPricingContract::class)->optionalCost($averageCost),
            'sale_price' => blank($salePrice) ? null : app(ProductPricingContract::class)->explicitConsumerPrice($salePrice),
        ];
    }

    private function nullableLookupId(mixed $value, string $model): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $lookup = $model::query()->whereKey((int) $value)->where('status', 'active')->first();
        if ($lookup === null) {
            throw new InvalidArgumentException(__('The selected catalog lookup value must exist and be active.'));
        }

        return (int) $lookup->id;
    }

    /** @param array<int, int|string> $valueIds */
    private function syncFilters(Product $product, array $valueIds): void
    {
        $validated = validator(['filter_value_ids' => $valueIds], [
            'filter_value_ids' => ['array'],
            'filter_value_ids.*' => ['integer', 'distinct'],
        ])->validate();
        $ids = array_map('intval', $validated['filter_value_ids']);
        $savedIds = $product->filterValues()->pluck('product_option_values.id')->map(fn ($id): int => (int) $id)->all();
        $values = ProductOptionValue::query()->with('group')->whereIn('id', $ids)->get();
        if ($values->count() !== count($ids) || $values->contains(fn ($value): bool => ($value->status !== 'active' || $value->group->status !== 'active') && ! in_array($value->id, $savedIds, true)
        )) {
            throw ValidationException::withMessages([
                'productForm.filter_value_ids' => __('Select active Product Filter values or retain the existing saved selections.'),
            ]);
        }

        $product->filterValues()->sync($ids);
        app(RecordAuditEvent::class)->execute(
            category: 'master_data',
            event: 'update_product_filters',
            source: $product,
            before: ['filter_value_ids' => $savedIds],
            after: ['filter_value_ids' => $ids],
        );
    }

    private function syncFamilyDescriptions(Product $family): void
    {
        $fields = $family->only([
            'name_ar', 'name_en', 'description_ar', 'description_en', 'model_number', 'unit_of_measure',
            'category_id', 'brand_id', 'dimension_length', 'dimension_width', 'dimension_height', 'dimension_unit',
            'weight', 'target_age', 'suitable_gender', 'character', 'key_points_ar', 'key_points_en', 'keywords_ar',
            'keywords_en', 'fractional_quantity',
        ]);
        $family->variants()->update($fields);
    }
}
